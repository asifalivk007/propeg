/**
 * Off-target screening on the results page.
 *
 * The reference assembly is not chosen here. It is picked on the Off-Target
 * tab of the design form and stored on the job, and api/offtarget.php reads it
 * from there, so a design can only ever be screened against the genome it was
 * set up for. This file only starts the search and draws what comes back.
 *
 * One search covers the whole job. Every program's guides go into it at once --
 * the worker deduplicates shared spacers and tags each hit with the program
 * numbers that use it -- so whichever program's button is clicked first pays
 * for the scan and every other program opens from the same result.
 *
 * Two places show that result:
 *   - a modal per program, holding only the guides that program uses;
 *   - #offtarget-export, hidden on screen, holding everything.
 * The export block exists because printResults() and exportCSV() both scrape
 * #printable-results for <table> elements. It sits after every program table so
 * the positional table index those and other consumers rely on stays valid.
 */
(function () {
    'use strict';

    // Read at boot, not here: this file is loaded from <head> and runs during
    // parse, while results.php writes window.propegOffTarget further down the
    // body. At load time there is nothing to read.
    var cfg = null;

    var POLL_MS = 3000;

    // Sites listed per guide. The scorer already caps what it stores; this is
    // the second cap, on what the page draws, so a guide with a thousand hits
    // cannot freeze the browser. The counts stay exact either way.
    var MAX_ROWS = 200;

    var result = null;      // the scored result, once it arrives
    var lastError = '';
    var statusText = '';
    var polling = false;
    var started = false;
    var openProgram = null; // which program the modal is showing
    var modal = null;

    // ---------------------------------------------------------------- render

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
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
        for (var i = 0; i < siteSeq.length; i++) {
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

    /** A table's own first row, so the CSV export is not a block of anonymous numbers. */
    function caption(text, columns) {
        return '<tr class="ot-caption"><th colspan="' + columns + '">'
            + escapeHtml(text) + '</th></tr>';
    }

    /**
     * Where this guide's own target sits in the assembly, if the search found
     * it. A spacer taken from the design should match the reference exactly
     * once; the location is worth stating, and its absence is worth shouting
     * about (see noOnTarget below).
     */
    function onTargetSite(q) {
        var sites = q.sites || [];
        for (var i = 0; i < sites.length; i++) {
            if (sites[i].mismatches === 0) {
                return sites[i];
            }
        }
        return null;
    }

    function siteLabel(site) {
        return site.chrom + ' : ' + site.position + ' (' + site.strand + ')';
    }

    /**
     * A guide with no perfect match has not been screened, whatever the scores
     * say. The spacer is lifted out of the target sequence, so it is in the
     * genome by construction unless the assembly is the wrong one, the target
     * is a transgene or a divergent cultivar, or -- the case worth catching --
     * the search itself came back empty. Reporting 100% specificity for that
     * would be reporting a failure as a clean bill of health.
     */
    function noOnTarget(q) {
        return (q.perfect_matches || 0) === 0;
    }

    /**
     * A PE3b nicking sgRNA is designed against the EDITED allele: its spacer
     * spans the edit, so it is absent from an unedited reference by
     * construction. For it, no perfect match is the expected result and not
     * the failed search noOnTarget is written to catch -- so it is neither
     * flagged nor stripped of its scores. The aggregate excludes perfect
     * matches anyway, so the numbers mean the same thing with or without one.
     * Only a guide whose every use is PE3b qualifies; a spacer that also
     * serves as a pegRNA or PE3 guide somewhere must still be in the genome.
     */
    function pe3bOnly(q) {
        var uses = q.uses || [];
        return uses.length > 0 && uses.every(function (u) {
            return (u.role || '').indexOf('PE3b') === 0;
        });
    }

    function summaryTable(res, queries, scope) {
        var maxMm = res.max_mismatches || 4;
        var columns = 7 + maxMm;
        var head = caption('Off-target summary ' + scope + ' — ' + genomeLine(res), columns)
            + '<tr><th>Guide</th><th>Spacer (5&prime;&ndash;3&prime;)</th><th>Used as</th>'
            + '<th>On-target site</th><th>Perfect matches</th>';
        for (var m = 1; m <= maxMm; m++) {
            head += '<th>' + m + ' mm</th>';
        }
        head += '<th>MIT specificity</th><th>CFD specificity</th></tr>';

        var body = '';
        queries.forEach(function (q, idx) {
            var on = onTargetSite(q);
            var edited = pe3bOnly(q);
            var missing = noOnTarget(q) && !edited;
            var row = '<tr' + (missing ? ' class="ot-nohit"' : '') + '>'
                + '<td>' + (idx + 1) + '</td>'
                + '<td class="ot-seq">' + escapeHtml(q.spacer) + '</td>'
                + '<td>' + escapeHtml(describeUses(q.uses)) + '</td>'
                + '<td>' + (on ? escapeHtml(siteLabel(on))
                    : (edited ? 'n/a &ndash; edited allele' : 'not found')) + '</td>'
                // A PE3b guide has no perfect match to count, so a bare 0
                // would read as a measurement rather than as "not applicable".
                + '<td>' + (edited && q.perfect_matches === 0 ? 'n/a' : q.perfect_matches) + '</td>';
            for (var m = 1; m <= maxMm; m++) {
                row += '<td>' + (q.counts[String(m)] || 0) + '</td>';
            }
            // With no on-target the two scores are arithmetic on an empty set,
            // which reads as 100 and means nothing.
            row += '<td>' + (missing ? 'n/a' : q.mit_specificity + (q.mit_approximate ? ' (approx.)' : '')) + '</td>'
                + '<td>' + (missing || q.cfd_specificity === null ? 'n/a' : q.cfd_specificity) + '</td></tr>';
            body += row;
        });

        return '<table><thead>' + head + '</thead><tbody>' + body + '</tbody></table>';
    }

    function guideSection(q, idx, maxMm) {
        var label = 'Guide ' + (idx + 1) + ': ' + q.spacer;
        var uses = describeUses(q.uses);
        var html = '<div class="offtarget-guide">'
            + '<h4>Guide ' + (idx + 1) + ': <span class="ot-seq">' + escapeHtml(q.spacer) + '</span> '
            + '<span class="offtarget-uses">' + escapeHtml(uses) + '</span></h4>';

        if (noOnTarget(q) && pe3bOnly(q)) {
            html += '<p class="offtarget-note">A PE3b nicking sgRNA is designed against the '
                + 'edited allele, so its spacer spans the edit and is absent from the unedited '
                + 'reference. Having no perfect match here is the expected result, not a failed '
                + 'search; the sites below are genuine near-matches elsewhere in the genome.</p>';
        } else if (noOnTarget(q)) {
            html += '<p class="offtarget-warning"><strong>The on-target site was not found.</strong> '
                + 'This spacer is taken from the sequence you submitted, so it should match this '
                + 'assembly exactly once. It did not, which usually means the assembly is not the '
                + 'one the target came from &ndash; or that the search returned nothing at all. '
                + 'Treat the scores below as unverified rather than as a clean result.</p>';
        }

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

        html += '<table><thead>'
            + caption('Off-target sites — ' + label + (uses ? ' (' + uses + ')' : ''), 9)
            + '<tr>'
            + '<th>Chromosome / scaffold</th><th>Position (1-based)</th><th>Strand</th>'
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

    function genomeLine(res) {
        var g = res.genome || {};
        return (g.common || '') + ' (' + (g.species || '') + ', ' + (g.accession || '') + ')';
    }

    function render(res, queries, scope) {
        var maxMm = res.max_mismatches || 4;
        var html = '<p class="offtarget-note"><strong>' + escapeHtml(genomeLine(res))
            + '</strong>, searched to ' + maxMm + ' mismatches.</p>';

        if (!queries.length) {
            return html + '<p class="offtarget-note">No guides from this design were searched.</p>';
        }

        // Every guide missing its own target is not a biological result. It
        // means the search produced nothing, and the likely causes are the
        // host's, not the design's -- so say that once, at the top, rather
        // than leaving a page of zeroes that reads like perfect specificity.
        var allEmpty = queries.every(function (q) { return (q.total_sites || 0) === 0; });
        if (allEmpty) {
            html += '<p class="offtarget-warning"><strong>This search found nothing at all, '
                + 'not even the on-target sites.</strong> Every spacer here is taken from the '
                + 'submitted sequence, so each should match the assembly it was screened against. '
                + 'A result of zero everywhere points at the installed assembly or the '
                + 'Cas-OFFinder/OpenCL setup on this server rather than at these guides. The '
                + 'scores below are meaningless until that is fixed.</p>';
        }

        html += summaryTable(res, queries, scope);
        queries.forEach(function (q, idx) {
            html += guideSection(q, idx, maxMm);
        });

        if (res.scoring && !res.scoring.cfd && res.scoring.cfd_withheld_because) {
            html += '<p class="offtarget-note">' + escapeHtml(res.scoring.cfd_withheld_because) + '</p>';
        }
        return html;
    }

    /**
     * The queries one program uses. A spacer shared by several programs shows
     * up under each of them, which is right: the search is deduplicated, the
     * design is not.
     */
    function queriesForProgram(res, programNo) {
        return (res.queries || []).filter(function (q) {
            return (q.uses || []).some(function (u) {
                return Number(u.program) === Number(programNo);
            });
        });
    }

    function paintExport() {
        var el = document.getElementById('offtarget-export');
        if (!el || !result) {
            return;
        }
        el.className = 'offtarget-export offtarget-body';
        el.innerHTML = render(result, result.queries || [], 'for every design in this job');
    }

    // ----------------------------------------------------------------- modal

    function buildModal() {
        modal = document.createElement('div');
        modal.className = 'pegrna-modal offtarget-modal';
        modal.id = 'offtarget-modal';
        modal.innerHTML =
            '<div class="pegrna-modal-content">'
            + '<div class="pegrna-modal-header">'
            + '<h3><i class="fas fa-crosshairs"></i> <span class="offtarget-modal-title">Off-target screening</span></h3>'
            + '<button class="pegrna-modal-close" type="button" aria-label="Close">&times;</button>'
            + '</div>'
            + '<div class="pegrna-modal-body">'
            + '<p class="offtarget-status"></p>'
            + '<div class="offtarget-body"></div>'
            + '</div>'
            + '<div class="pegrna-modal-footer">'
            + '<button class="btn secondary" type="button">Close</button>'
            + '</div>'
            + '</div>';
        document.body.appendChild(modal);

        modal.querySelector('.pegrna-modal-close').addEventListener('click', close);
        modal.querySelector('.pegrna-modal-footer .btn').addEventListener('click', close);
        // Clicking the backdrop, but not the panel itself.
        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                close();
            }
        });
    }

    function close() {
        openProgram = null;
        if (modal) {
            modal.classList.remove('active');
        }
    }

    /** Draw whatever is currently known into the open modal. */
    function paintModal() {
        if (!modal || openProgram === null) {
            return;
        }
        modal.querySelector('.offtarget-modal-title').textContent =
            'Off-target screening — Program ' + openProgram;

        var statusEl = modal.querySelector('.offtarget-status');
        var bodyEl = modal.querySelector('.offtarget-body');

        statusEl.className = 'offtarget-status' + (lastError ? ' error' : '');
        statusEl.textContent = lastError || statusText;

        if (result) {
            bodyEl.innerHTML = render(result, queriesForProgram(result, openProgram),
                'for Program ' + openProgram);
        } else {
            bodyEl.innerHTML = '';
        }
    }

    // ---------------------------------------------------------------- server

    function apply(data) {
        if (!data || !data.status) {
            return false;
        }
        if (data.status === 'idle') {
            statusText = '';
            lastError = '';
            return true;
        }
        if (data.status === 'queued' || data.status === 'running') {
            var stage = data.stage ? ' (' + data.stage + ')' : '';
            statusText = 'Searching ' + cfg.label + stage + '. This '
                + (cfg.wait || 'may take a few minutes')
                + '. You can close this window and come back to it.';
            lastError = '';
            return false;
        }
        if (data.status === 'error') {
            lastError = data.error || 'The off-target search failed.';
            statusText = '';
            return true;
        }
        if (data.status === 'done' && data.result) {
            result = data.result;
            statusText = '';
            lastError = '';
            paintExport();
            return true;
        }
        return false;
    }

    function poll(deadline) {
        window.setTimeout(function () {
            fetch('api/offtarget.php?job=' + encodeURIComponent(cfg.job), { cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    var done = apply(data);
                    paintModal();
                    if (done) {
                        polling = false;
                        return;
                    }
                    if (Date.now() > deadline) {
                        polling = false;
                        lastError = 'The search is taking longer than expected. '
                            + 'Reload this page later to pick up the result.';
                        paintModal();
                        return;
                    }
                    poll(deadline);
                })
                .catch(function () {
                    // A dropped poll is not a failed search; keep trying until
                    // the deadline rather than reporting an error nobody can
                    // act on.
                    if (Date.now() <= deadline) {
                        poll(deadline);
                    } else {
                        polling = false;
                    }
                });
        }, POLL_MS);
    }

    function deadline() {
        return Date.now() + ((cfg.timeout || 900) + 120) * 1000;
    }

    function ensurePolling() {
        if (!polling) {
            polling = true;
            poll(deadline());
        }
    }

    function start() {
        started = true;
        statusText = 'Queuing the search…';
        lastError = '';
        paintModal();

        fetch('api/offtarget.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ job: cfg.job })
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var done = apply(data);
                paintModal();
                if (!done) {
                    ensurePolling();
                }
            })
            .catch(function () {
                lastError = 'The search could not be started. Please try again.';
                started = false;
                paintModal();
            });
    }

    // ------------------------------------------------------------------ open

    function open(programNo) {
        if (!cfg) {
            return;       // boot found no job to screen
        }
        if (!modal) {
            buildModal();
        }
        openProgram = programNo;
        modal.classList.add('active');
        paintModal();

        if (result || lastError) {
            return;           // already known, nothing to ask the server
        }
        if (polling) {
            return;           // a search is already under way
        }
        if (!started) {
            start();
        }
    }

    window.PropegOffTarget = { open: open };

    // A result from an earlier visit, or a search still running from one. Asked
    // for once on load so the export block is populated for Print and Export
    // CSV even if nobody opens a modal.
    function resume() {
        fetch('api/offtarget.php?job=' + encodeURIComponent(cfg.job), { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && (data.status === 'queued' || data.status === 'running')) {
                    started = true;
                    apply(data);
                    paintModal();
                    ensurePolling();
                    return;
                }
                apply(data);
                paintModal();
            })
            .catch(function () { /* nothing cached, nothing to say */ });
    }

    function boot() {
        cfg = window.propegOffTarget;
        if (!cfg || !cfg.enabled || !cfg.job) {
            cfg = null;
            return;
        }
        resume();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
