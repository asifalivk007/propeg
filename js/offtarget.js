/**
 * Off-target screening panel on the results page.
 *
 * The panel is server-rendered empty; everything below fills it from
 * api/offtarget.php. On load it asks once for an existing result, so a search
 * run earlier comes straight back without recomputing -- the scored JSON lives
 * beside the design for as long as the design does.
 *
 * Tables are plain <table> elements inside #printable-results on purpose:
 * printResults() and exportCSV() both scrape that container for tables, so the
 * off-target hits reach the printout and the CSV without either of those
 * functions knowing this feature exists.
 */
(function () {
    'use strict';

    // This file is loaded from <head> alongside the other page scripts, so the
    // panel does not exist yet when it runs. Everything below is set up once
    // the document is parsed -- reading the element at load time would find
    // nothing and silently do nothing at all.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    function init() {

    var card = document.getElementById('offtarget-card');
    if (!card) {
        return;
    }

    var jobId = card.getAttribute('data-job');
    var select = document.getElementById('offtarget-genome');
    var runBtn = document.getElementById('offtarget-run');
    var statusEl = document.getElementById('offtarget-status');
    var resultsEl = document.getElementById('offtarget-results');

    var POLL_MS = 3000;
    var pollTimer = null;

    // Sites listed per guide. The scorer already caps what it stores; this is
    // the second cap, on what the page draws, so a guide with a thousand hits
    // cannot freeze the browser. The counts stay exact either way.
    var MAX_ROWS = 200;

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function setStatus(text, kind) {
        statusEl.textContent = text || '';
        statusEl.className = 'offtarget-status' + (kind === 'error' ? ' error' : '');
    }

    function selectedOption() {
        return select.options[select.selectedIndex] || null;
    }

    function setBusy(busy) {
        runBtn.disabled = busy;
        select.disabled = busy;
    }

    /** Pick the first assembly that is actually installed. */
    function selectFirstAvailable() {
        for (var i = 0; i < select.options.length; i++) {
            if (!select.options[i].disabled) {
                select.selectedIndex = i;
                return true;
            }
        }
        return false;
    }

    function describeUses(uses) {
        if (!uses || !uses.length) {
            return '';
        }
        return uses.map(function (u) {
            return 'Program ' + u.program + ' ' + u.role;
        }).join('; ');
    }

    /**
     * The matched site with its mismatched bases marked and its PAM set apart.
     * The PAM is whatever follows the spacer, so this works for NGG, NG and a
     * custom PAM alike.
     */
    function renderSite(spacer, siteSeq) {
        var out = '';
        var i;
        for (i = 0; i < siteSeq.length; i++) {
            var base = escapeHtml(siteSeq.charAt(i));
            if (i >= spacer.length) {
                out += '<span class="ot-pam">' + base + '</span>';
            } else if (siteSeq.charAt(i) !== spacer.charAt(i)) {
                out += '<span class="ot-mm">' + base + '</span>';
            } else {
                out += base;
            }
        }
        return out;
    }

    function summaryTable(result) {
        var maxMm = result.max_mismatches || 4;
        var head = '<tr><th>Guide</th><th>Spacer (5&prime;&ndash;3&prime;)</th><th>Used as</th>'
            + '<th>Perfect matches</th>';
        for (var m = 1; m <= maxMm; m++) {
            head += '<th>' + m + ' mm</th>';
        }
        head += '<th>MIT specificity</th><th>CFD specificity</th></tr>';

        var body = '';
        result.queries.forEach(function (q, idx) {
            var row = '<tr><td>' + (idx + 1) + '</td>'
                + '<td class="ot-seq">' + escapeHtml(q.spacer) + '</td>'
                + '<td>' + escapeHtml(describeUses(q.uses)) + '</td>'
                + '<td>' + q.perfect_matches + '</td>';
            for (var m = 1; m <= maxMm; m++) {
                row += '<td>' + (q.counts[String(m)] || 0) + '</td>';
            }
            row += '<td>' + q.mit_specificity + (q.mit_approximate ? ' (approx.)' : '') + '</td>'
                + '<td>' + (q.cfd_specificity === null ? 'n/a' : q.cfd_specificity) + '</td></tr>';
            body += row;
        });

        return '<table><thead>' + head + '</thead><tbody>' + body + '</tbody></table>';
    }

    function guideSection(q, idx, maxMm) {
        var html = '<div class="offtarget-guide">'
            + '<h4>Guide ' + (idx + 1) + ': <span class="ot-seq">' + escapeHtml(q.spacer) + '</span> '
            + '<span class="offtarget-uses">' + escapeHtml(describeUses(q.uses)) + '</span></h4>';

        if (!q.sites.length) {
            html += '<p class="offtarget-note">No site in this assembly matches within '
                + maxMm + ' mismatches.</p></div>';
            return html;
        }

        var rows = '';
        q.sites.slice(0, MAX_ROWS).forEach(function (site) {
            var cls = site.mismatches === 0 ? ' class="ot-perfect"' : '';
            rows += '<tr' + cls + '>'
                + '<td>' + escapeHtml(site.chrom) + '</td>'
                + '<td>' + site.position + '</td>'
                + '<td>' + escapeHtml(site.strand) + '</td>'
                + '<td class="ot-seq">' + renderSite(q.spacer, site.sequence) + '</td>'
                + '<td>' + site.mismatches + '</td>'
                + '<td>' + (site.mismatch_positions.join(', ') || '&ndash;') + '</td>'
                + '<td>' + site.seed_mismatches + '</td>'
                + '<td>' + (site.cfd === undefined ? '&ndash;' : site.cfd.toFixed(4)) + '</td>'
                + '<td>' + (site.mit === undefined ? '&ndash;' : site.mit.toFixed(2)) + '</td>'
                + '</tr>';
        });

        html += '<table><thead><tr>'
            + '<th>Sequence name</th><th>Position (1-based)</th><th>Strand</th>'
            + '<th>Site (mismatches in red, PAM in green)</th><th>Mismatches</th>'
            + '<th>Mismatch positions</th><th>In seed</th><th>CFD</th><th>MIT</th>'
            + '</tr></thead><tbody>' + rows + '</tbody></table>';

        var hidden = q.sites.length - Math.min(q.sites.length, MAX_ROWS) + (q.sites_truncated || 0);
        if (hidden > 0) {
            html += '<p class="offtarget-note">' + hidden
                + ' further site(s) are not listed. The counts above include them.</p>';
        }
        html += '</div>';
        return html;
    }

    function render(result) {
        var maxMm = result.max_mismatches || 4;
        var genome = result.genome || {};
        var html = '<p class="offtarget-note"><strong>'
            + escapeHtml(genome.common || '') + '</strong> ('
            + escapeHtml(genome.species || '') + ', ' + escapeHtml(genome.accession || '')
            + '), searched to ' + maxMm + ' mismatches.</p>';

        html += summaryTable(result);

        result.queries.forEach(function (q, idx) {
            html += guideSection(q, idx, maxMm);
        });

        html += '<p class="offtarget-note">'
            + 'A perfect match is normally the intended target itself, so perfect matches are '
            + 'counted separately and left out of both specificity scores. '
            + '&ldquo;In seed&rdquo; counts mismatches in the ' + (result.scoring.seed_length || 12)
            + ' nt next to the PAM, where a mismatch is most disruptive. '
            + 'CFD (Doench <em>et al.</em> 2016) and MIT (Hsu <em>et al.</em> 2013) were calibrated '
            + 'for SpCas9 nuclease in human cells; they rank candidate guides, they do not predict '
            + 'editing rates in a plant. Sites are found by sequence similarity alone and have not '
            + 'been verified experimentally.';
        if (result.scoring && !result.scoring.cfd && result.scoring.cfd_withheld_because) {
            html += ' ' + escapeHtml(result.scoring.cfd_withheld_because);
        }
        html += '</p>';

        resultsEl.innerHTML = html;
    }

    function apply(data) {
        if (!data || !data.status) {
            return false;
        }
        if (data.status === 'idle') {
            setStatus('');
            setBusy(false);
            return true;
        }
        if (data.status === 'queued' || data.status === 'running') {
            var stage = data.stage ? ' (' + data.stage + ')' : '';
            var opt = selectedOption();
            var hint = opt ? opt.getAttribute('data-wait') : '';
            setStatus('Searching' + stage + '. This ' + (hint || 'may take a few minutes')
                + '; you can leave this page open.');
            setBusy(true);
            return false;
        }
        if (data.status === 'error') {
            setStatus(data.error || 'The off-target search failed.', 'error');
            setBusy(false);
            return true;
        }
        if (data.status === 'done' && data.result) {
            setStatus('');
            render(data.result);
            setBusy(false);
            // Keep the dropdown on the assembly these results came from, so
            // the page never shows one genome's hits under another's name.
            if (data.result.genome && data.result.genome.accession) {
                select.value = data.result.genome.accession;
            }
            return true;
        }
        return false;
    }

    function poll(deadline) {
        if (pollTimer) {
            window.clearTimeout(pollTimer);
        }
        pollTimer = window.setTimeout(function () {
            fetch('api/offtarget.php?job=' + encodeURIComponent(jobId), { cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (apply(data)) {
                        return;
                    }
                    if (Date.now() > deadline) {
                        setStatus('The search is taking longer than expected. '
                            + 'Reload this page later to pick up the result.', 'error');
                        setBusy(false);
                        return;
                    }
                    poll(deadline);
                })
                .catch(function () {
                    // A dropped poll is not a failed search; keep trying until
                    // the deadline rather than reporting an error the user
                    // cannot act on.
                    if (Date.now() <= deadline) {
                        poll(deadline);
                    }
                });
        }, POLL_MS);
    }

    function run() {
        var opt = selectedOption();
        if (!opt || opt.disabled) {
            setStatus('Choose a reference genome that is installed on this server.', 'error');
            return;
        }
        resultsEl.innerHTML = '';
        setBusy(true);
        setStatus('Queuing the search\u2026');

        fetch('api/offtarget.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ job: jobId, genome: opt.value })
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (apply(data)) {
                    return;
                }
                var timeout = parseInt(opt.getAttribute('data-timeout'), 10) || 900;
                poll(Date.now() + (timeout + 120) * 1000);
            })
            .catch(function () {
                setStatus('The search could not be started. Please try again.', 'error');
                setBusy(false);
            });
    }

    runBtn.addEventListener('click', run);

    if (!selectFirstAvailable()) {
        setStatus('No reference assembly is installed on this server yet.', 'error');
        runBtn.disabled = true;
    }

    // An earlier result for this design, if there is one.
    fetch('api/offtarget.php?job=' + encodeURIComponent(jobId), { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && (data.status === 'queued' || data.status === 'running')) {
                var opt = selectedOption();
                var timeout = parseInt(opt && opt.getAttribute('data-timeout'), 10) || 900;
                apply(data);
                poll(Date.now() + (timeout + 120) * 1000);
                return;
            }
            apply(data);
        })
        .catch(function () { /* nothing cached, nothing to say */ });

    }
}());
