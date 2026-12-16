(function () {
    const cfg = window.zyRocketCfg || {};
    if (!cfg.ajax_url || !cfg.nonce) return;

    const toastEl = document.getElementById('zyr-toast');
    let toastTimer = null;
    const notify = (msg) => {
        if (!toastEl || !msg) return;
        toastEl.textContent = msg;
        toastEl.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('show'), 3200);
    };

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const postAjax = async (action, payload = {}) => {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('nonce', cfg.nonce);
        Object.keys(payload).forEach((k) => fd.append(k, payload[k]));
        const res = await fetch(cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' });
        const json = await res.json();
        if (!json.success) {
            throw new Error((json.data && json.data.message) || 'Request failed');
        }
        return json.data;
    };

    const collectForm = (form) => {
        const payload = {};
        form.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
            if (cb.name) payload[cb.name] = cb.checked;
        });
        form.querySelectorAll('input:not([type="checkbox"]), select, textarea').forEach((el) => {
            if (el.name) payload[el.name] = el.value;
        });
        return payload;
    };

    // Tabs + hash state
    const tabs = document.querySelectorAll('.zyr-tab');
    const panels = document.querySelectorAll('.zyr-panel');
    const activateTab = (name) => {
        tabs.forEach((t) => t.classList.toggle('active', t.dataset.tab === name));
        panels.forEach((p) => p.classList.toggle('active', p.id === `tab-${name}`));
    };
    tabs.forEach((t) => t.addEventListener('click', () => {
        activateTab(t.dataset.tab);
        if (history.replaceState) history.replaceState(null, '', `#${t.dataset.tab}`);
    }));
    if (window.location.hash) {
        const h = window.location.hash.replace('#', '');
        if (document.getElementById(`tab-${h}`)) activateTab(h);
    }

    // Settings forms
    document.querySelectorAll('.zyr-settings-form').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = form.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            try {
                const data = await postAjax('zycom_rocket_save_settings', { settings: JSON.stringify(collectForm(form)) });
                notify(data.message);
            } catch (err) {
                notify(err.message);
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    });

    // Presets
    document.querySelectorAll('.zyr-preset-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
                const data = await postAjax('zycom_rocket_apply_preset', { preset: btn.dataset.preset });
                notify(data.message);
                setTimeout(() => window.location.reload(), 600);
            } catch (err) {
                notify(err.message);
                btn.disabled = false;
            }
        });
    });

    // Purge & Preload
    const updateCacheKpis = (st) => {
        if (!st) return;
        const f = document.getElementById('zyr-kpi-files');
        const sz = document.getElementById('zyr-kpi-size');
        if (f) f.textContent = st.cached_files;
        if (sz) sz.textContent = `${st.cached_human} on disk`;
    };

    const runPurge = async (flushObj, preload) => {
        try {
            const data = await postAjax('zycom_rocket_purge_cache', { flush_obj: flushObj ? 1 : 0, preload: preload ? 1 : 0 });
            updateCacheKpis(data.stats);
            notify(data.message);
        } catch (err) {
            notify(err.message);
        }
    };
    document.getElementById('zyr-top-purge')?.addEventListener('click', () => runPurge(true, true));
    document.getElementById('zyr-btn-purge-all')?.addEventListener('click', () => runPurge(true, false));

    const runPreload = async () => {
        activateTab('overview');
        const wrap = document.getElementById('zyr-preload-wrap');
        const fill = document.getElementById('zyr-preload-fill');
        const meta = document.getElementById('zyr-preload-meta');
        wrap.style.display = 'block';
        fill.style.width = '5%';
        meta.textContent = 'Building page queue...';
        try {
            const init = await postAjax('zycom_rocket_preload_start');
            let st = init.state;
            while (st && st.running) {
                const step = await postAjax('zycom_rocket_preload_step');
                st = step.state;
                updateCacheKpis(step.stats);
                const pct = st.total > 0 ? Math.min(100, Math.round((st.done / st.total) * 100)) : 100;
                fill.style.width = `${pct}%`;
                meta.textContent = `Warmed ${st.done}/${st.total} pages (${st.warmed} ok) — ${st.last_url || ''}`;
            }
            fill.style.width = '100%';
            notify('Cache preloading finished!');
        } catch (err) {
            notify(err.message);
        }
    };
    document.getElementById('zyr-top-preload')?.addEventListener('click', runPreload);
    document.getElementById('zyr-btn-preload-run')?.addEventListener('click', runPreload);

    // Telegram Backup
    const renderTgLogs = (logs) => {
        const box = document.getElementById('zyr-tg-logs');
        if (!box || !Array.isArray(logs) || !logs.length) return;
        box.innerHTML = `<div class="zyr-table-wrap"><table class="zyr-table"><thead><tr><th>Time (UTC)</th><th>Scope</th><th>Size</th><th>Result</th></tr></thead><tbody>${logs.map((lg) => `<tr><td data-label="Time">${esc(new Date((lg.time || 0) * 1000).toISOString().slice(0, 16).replace('T', ' '))}</td><td data-label="Scope">${esc(lg.scope)}</td><td data-label="Size">${esc(lg.size)}</td><td data-label="Result"><span class="zyr-badge ${lg.ok ? 'ok' : 'fail'}">${esc(lg.message)}</span></td></tr>`).join('')}</tbody></table></div>`;
    };

    document.getElementById('zyr-tg-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        try {
            const data = await postAjax('zycom_rocket_tg_save_confirm', { settings: JSON.stringify(collectForm(form)) });
            notify(data.message);
        } catch (err) {
            notify(err.message);
        } finally {
            if (btn) btn.disabled = false;
        }
    });

    document.getElementById('zyr-tg-now')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        btn.disabled = true;
        notify('Creating backup & uploading to Telegram...');
        try {
            const data = await postAjax('zycom_rocket_tg_backup_now');
            renderTgLogs(data.logs);
            notify(data.message);
        } catch (err) {
            notify(err.message);
        } finally {
            btn.disabled = false;
        }
    });

    // Images
    document.getElementById('zyr-img-run')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const wrap = document.getElementById('zyr-img-wrap');
        const fill = document.getElementById('zyr-img-fill');
        const meta = document.getElementById('zyr-img-meta');
        btn.disabled = true;
        wrap.style.display = 'block';
        try {
            let res;
            do {
                res = await postAjax('zycom_rocket_img_step');
                const st = res.stats;
                const pct = st.total_images > 0 ? Math.min(100, Math.round((st.optimized / st.total_images) * 100)) : 100;
                fill.style.width = `${pct}%`;
                meta.textContent = `Optimized ${st.optimized}/${st.total_images} images (${st.saved_human} saved)`;
                if (res.processed === 0) break;
            } while (res.stats.remaining > 0);
            notify('Image optimization complete!');
        } catch (err) {
            notify(err.message);
        } finally {
            btn.disabled = false;
        }
    });
    document.getElementById('zyr-img-restore')?.addEventListener('click', async () => {
        if (!confirm('Restore original images and remove generated WebP files?')) return;
        try { notify((await postAjax('zycom_rocket_img_restore')).message); } catch (err) { notify(err.message); }
    });
    document.getElementById('zyr-img-purge-bk')?.addEventListener('click', async () => {
        if (!confirm('Delete stored original image backups?')) return;
        try { notify((await postAjax('zycom_rocket_img_purge_backups')).message); } catch (err) { notify(err.message); }
    });

    // DB Clean
    document.querySelectorAll('.zyr-db-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
                const res = await postAjax('zycom_rocket_db_clean', { target: btn.dataset.target });
                const c = res.counts || {};
                Object.keys(c).forEach((k) => {
                    const el = document.getElementById(`zyr-db-${k}`);
                    if (el) el.textContent = c[k];
                });
                const kpi = document.getElementById('zyr-kpi-db');
                if (kpi && c.total !== undefined) kpi.textContent = c.total;
                notify('Database cleaned!');
            } catch (err) {
                notify(err.message);
            } finally {
                btn.disabled = false;
            }
        });
    });

    // Health
    document.getElementById('zyr-health-run')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const out = document.getElementById('zyr-health-out');
        btn.disabled = true;
        out.innerHTML = '<p class="zyr-hint">Running checks...</p>';
        try {
            const res = await postAjax('zycom_rocket_health_run');
            let html = (res.checks || []).map((c) => `
                <div class="zyr-hc">
                    <div class="zyr-hc-top"><strong>${esc(c.title)}</strong><span class="zyr-badge ${esc(c.status)}">${esc(c.value)}</span></div>
                    <div class="zyr-hint" style="margin:0">${esc(c.detail)}</div>
                </div>`).join('');
            if (res.autoload && res.autoload.length) {
                html += '<h3 class="zyr-sub-h">Top Autoloaded Options</h3><div class="zyr-table-wrap"><table class="zyr-table"><tbody>'
                    + res.autoload.map((a) => `<tr><td><code>${esc(a.name)}</code></td><td>${esc((a.bytes / 1024).toFixed(1))} KB</td></tr>`).join('')
                    + '</tbody></table></div>';
            }
            out.innerHTML = html;
        } catch (err) {
            out.innerHTML = `<p class="zyr-hint">${esc(err.message)}</p>`;
        } finally {
            btn.disabled = false;
        }
    });

    // Malware Scanner
    const modal = document.getElementById('zyr-modal');
    document.getElementById('zyr-modal-close')?.addEventListener('click', () => modal?.classList.remove('open'));

    const renderFindings = (findings) => {
        const box = document.getElementById('zyr-mw-results');
        if (!findings || !findings.length) {
            box.innerHTML = '<p class="zyr-hint">No suspicious files or core mismatches found.</p>';
            return;
        }
        box.innerHTML = `<div class="zyr-table-wrap" style="margin-top:12px"><table class="zyr-table"><thead><tr><th>Severity</th><th>File</th><th>Issue</th><th>Actions</th></tr></thead><tbody>${findings.map((f) => `
            <tr>
                <td data-label="Severity"><span class="zyr-badge ${esc(f.severity)}">${esc(f.severity)}</span></td>
                <td data-label="File"><code>${esc(f.file)}:${esc(f.line)}</code></td>
                <td data-label="Issue">${esc(f.rule)}</td>
                <td data-label="Actions">
                    ${f.line > 0 ? `<button type="button" class="zyr-btn zyr-btn-xs zyr-btn-ghost zyr-mw-snippet" data-file="${esc(f.file)}" data-line="${esc(f.line)}">Code</button> ` : ''}
                    <button type="button" class="zyr-btn zyr-btn-xs zyr-btn-ghost zyr-mw-ignore" data-file="${esc(f.file)}">Ignore</button>
                    ${f.can_quarantine ? ` <button type="button" class="zyr-btn zyr-btn-xs zyr-btn-danger zyr-mw-quarantine" data-file="${esc(f.file)}">Quarantine</button>` : ''}
                </td>
            </tr>`).join('')}</tbody></table></div>`;
    };

    document.getElementById('zyr-mw-run')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const wrap = document.getElementById('zyr-mw-wrap');
        const fill = document.getElementById('zyr-mw-fill');
        const meta = document.getElementById('zyr-mw-meta');
        btn.disabled = true;
        wrap.style.display = 'block';
        try {
            await postAjax('zycom_rocket_malware_start');
            let res;
            do {
                res = await postAjax('zycom_rocket_malware_step');
                const pct = res.total_files > 0 ? Math.min(100, Math.round((res.scanned_files / res.total_files) * 100)) : 50;
                fill.style.width = `${res.running ? pct : 100}%`;
                meta.textContent = res.running
                    ? `Scanning ${res.scanned_files}/${res.total_files} files (${res.findings_so_far || 0} findings)`
                    : `Done: ${res.critical} Critical, ${res.warnings} Warnings`;
            } while (res && res.running);
            document.getElementById('zyr-mw-summary').textContent = `${res.critical} Critical, ${res.warnings} Warnings`;
            renderFindings(res.findings);
            notify(res.clean ? 'No issues found!' : 'Scan finished — review findings');
        } catch (err) {
            notify(err.message);
        } finally {
            btn.disabled = false;
        }
    });

    document.addEventListener('click', async (e) => {
        const snip = e.target.closest('.zyr-mw-snippet');
        if (snip) {
            try {
                const res = await postAjax('zycom_rocket_malware_snippet', { file: snip.dataset.file, line: snip.dataset.line });
                if (res.ok) {
                    document.getElementById('zyr-modal-title').textContent = res.file;
                    document.getElementById('zyr-modal-body').innerHTML = res.lines.map((l) => `<div class="zyr-code-line ${l.active ? 'active' : ''}"><span class="zyr-code-num">${esc(l.num)}</span><span>${esc(l.code)}</span></div>`).join('');
                    modal.classList.add('open');
                }
            } catch (err) { notify(err.message); }
        }
        const ign = e.target.closest('.zyr-mw-ignore');
        if (ign) {
            try {
                const res = await postAjax('zycom_rocket_malware_whitelist', { file: ign.dataset.file });
                ign.closest('tr')?.remove();
                notify(res.message);
            } catch (err) { notify(err.message); }
        }
        const quar = e.target.closest('.zyr-mw-quarantine');
        if (quar && confirm(`Move ${quar.dataset.file} into quarantine?`)) {
            try {
                await postAjax('zycom_rocket_malware_quarantine', { file: quar.dataset.file });
                quar.closest('tr')?.remove();
                notify('File moved to quarantine.');
            } catch (err) { notify(err.message); }
        }
        const rest = e.target.closest('.zyr-mw-restore');
        if (rest) {
            try {
                await postAjax('zycom_rocket_malware_restore', { qname: rest.dataset.qname });
                rest.closest('tr')?.remove();
                notify('File restored.');
            } catch (err) { notify(err.message); }
        }
    });

    // Tools Export / Import / Reset
    document.getElementById('zyr-export-btn')?.addEventListener('click', async () => {
        try {
            document.getElementById('zyr-settings-json').value = (await postAjax('zycom_rocket_export_settings')).json;
            notify('Settings exported.');
        } catch (err) { notify(err.message); }
    });
    document.getElementById('zyr-import-btn')?.addEventListener('click', async () => {
        try {
            notify((await postAjax('zycom_rocket_import_settings', { json: document.getElementById('zyr-settings-json').value })).message);
            setTimeout(() => window.location.reload(), 600);
        } catch (err) { notify(err.message); }
    });
    document.getElementById('zyr-reset-btn')?.addEventListener('click', async () => {
        if (!confirm('Reset all ZYCOM Rocket settings to defaults?')) return;
        try {
            notify((await postAjax('zycom_rocket_reset_settings')).message);
            setTimeout(() => window.location.reload(), 600);
        } catch (err) { notify(err.message); }
    });
})();
