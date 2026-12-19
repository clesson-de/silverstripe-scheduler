/**
 * Live job list of the Scheduler admin (SchedulerJobsField).
 *
 * The whole widget is rendered from one state object that the server
 * delivers via the field's `state` endpoint. The state is polled every
 * `refreshMs` while idle and every `runningPollMs` while a job runs. All
 * structural actions (sorting, adding, deleting, "Run all") are locked while
 * any job is running; the server refuses them as well.
 */
(function () {
    'use strict';

    const RUN_ALL_TIMEOUT_MS = 15 * 60 * 1000;
    const FLASH_MS = 2000;
    const PROGRESS_TICK_MS = 200;
    const PROGRESS_CAP_PERCENT = 95;
    const MESSAGE_MS = 15000;
    const SVG_NS = 'http://www.w3.org/2000/svg';

    /** Paths of the icons in the action column, drawn on a 24 x 24 grid. */
    const ACTION_ICONS = {
        run: { d: 'M8 5.5v13l10.5-6.5z', fill: true },
        cancel: { d: 'M7 7l10 10M17 7L7 17' },
        success: { d: 'M5.5 12.5l4.5 4.5 8.5-9.5' },
        error: { d: 'M12 5.5v8.5M12 18.4v.1' },
    };

    function actionIcon(name) {
        const icon = ACTION_ICONS[name];
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'scheduler-jobs__action-svg');
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', icon.d);
        path.setAttribute('fill', icon.fill ? 'currentColor' : 'none');
        path.setAttribute('stroke', 'currentColor');
        path.setAttribute('stroke-width', icon.fill ? '1.5' : '2.2');
        path.setAttribute('stroke-linecap', 'round');
        path.setAttribute('stroke-linejoin', 'round');
        svg.appendChild(path);
        return svg;
    }

    /** Default task icon: a terminal window with a ">_" prompt. */
    function defaultIcon() {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'scheduler-jobs__icon-svg');
        [
            ['rect', { x: '2.5', y: '4', width: '19', height: '16', rx: '3', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8' }],
            ['path', { d: 'M2.5 8h19', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.4', opacity: '0.45' }],
            ['path', { d: 'M7 11.5l3 2.5-3 2.5', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }],
            ['path', { d: 'M12.5 16.5h4.5', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linecap': 'round' }],
        ].forEach(([tag, attrs]) => {
            const node = document.createElementNS(SVG_NS, tag);
            Object.entries(attrs).forEach(([k, v]) => node.setAttribute(k, v));
            svg.appendChild(node);
        });
        return svg;
    }

    /** Tiny element factory: el('td', {class: 'x', text: 'y'}, [children]). */
    function el(tag, attrs, children) {
        const node = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([k, v]) => {
            if (v === null || v === undefined || v === false) return;
            if (k === 'class') node.className = v;
            else if (k === 'text') node.textContent = v;
            else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
            else node.setAttribute(k, v === true ? '' : v);
        });
        (children || []).forEach(child => {
            if (child === null || child === undefined || child === false) return;
            node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
        });
        return node;
    }

    function format(template, values) {
        return String(template).replace(/\{(\w+)\}/g, (m, key) => (key in values ? values[key] : m));
    }

    class JobsWidget {
        constructor(root, config) {
            this.root = root;
            this.config = config;
            this.t = config.i18n || {};
            this.state = config.state || { running: false, jobs: [] };
            this.timer = null;
            this.inFlight = false;
            this.dragging = null;
            this.busy = new Set();        // job IDs dispatched from this page, not yet finished
            this.flashes = new Map();     // job ID -> {success, until}
            this.waiters = [];            // run-all promises waiting for a job to finish
            this.runAll = null;           // {index, total, jobId} while "Run all" is active
            this.message = '';
            this.error = null;            // {text, until} of the last failed start or stop
            this.cancelling = new Set();  // job IDs the user is stopping
            this.dateFormat = new Intl.DateTimeFormat(config.locale || undefined, {
                weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit',
            });

            this.build();
            this.render();
            this.schedule();
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') this.schedule(0);
            });
        }

        /* ---------- state ---------- */

        isLocked() {
            return Boolean(this.state.running || this.runAll || this.busy.size);
        }

        schedule(delay) {
            if (this.timer) window.clearTimeout(this.timer);
            const fast = this.state.running || this.runAll || this.busy.size;
            const wait = delay !== undefined ? delay : (fast ? this.config.runningPollMs : this.config.refreshMs);
            this.timer = window.setTimeout(() => this.refresh(), wait);
        }

        refresh() {
            if (!this.root.isConnected) return;
            if (document.visibilityState === 'hidden' || this.inFlight) {
                this.schedule();
                return;
            }
            this.inFlight = true;
            this.request(this.config.urls.state)
                .then(state => this.applyState(state))
                .catch(() => { /* keep the last state, retry on the next tick */ })
                .finally(() => {
                    this.inFlight = false;
                    this.schedule();
                });
        }

        applyState(state) {
            const previous = new Map(this.state.jobs.map(job => [job.id, job]));
            this.state = state;
            state.jobs.forEach(job => {
                const before = previous.get(job.id);
                const finished = !job.running && (
                    (before && before.running)
                    || (this.busy.has(job.id) && (!before || before.lastRunAt !== job.lastRunAt || before.lastStatus !== job.lastStatus))
                );
                if (finished) this.onJobFinished(job);
            });
            if (!this.dragging) this.render();
        }

        onJobFinished(job) {
            this.busy.delete(job.id);
            this.cancelling.delete(job.id);
            if (job.lastStatus !== this.config.cancelledStatus) {
                const success = job.lastStatus === this.config.successStatus;
                this.flashes.set(job.id, { success: success, until: Date.now() + FLASH_MS });
            }
            window.setTimeout(() => this.render(), FLASH_MS + 50);
            this.waiters = this.waiters.filter(waiter => {
                if (waiter.jobId !== job.id) return true;
                waiter.resolve(job);
                return false;
            });
        }

        waitForJob(jobId) {
            return new Promise((resolve, reject) => {
                const waiter = { jobId: jobId, resolve: resolve };
                this.waiters.push(waiter);
                window.setTimeout(() => {
                    if (!this.waiters.includes(waiter)) return;
                    this.waiters = this.waiters.filter(w => w !== waiter);
                    reject(new Error(this.t.timeout));
                }, RUN_ALL_TIMEOUT_MS);
            });
        }

        /* ---------- server calls ---------- */

        request(url, data) {
            const options = {
                method: data ? 'POST' : 'GET',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            };
            if (data) {
                const body = new URLSearchParams();
                body.append(this.config.token.name, this.config.token.value);
                Object.entries(data).forEach(([key, value]) => {
                    (Array.isArray(value) ? value : [value]).forEach(v => body.append(Array.isArray(value) ? key + '[]' : key, String(v)));
                });
                options.body = body;
            }
            return fetch(url, options).then(response => {
                if (!response.ok) {
                    const error = new Error(this.t.requestFailed);
                    error.status = response.status;
                    throw error;
                }
                return response.json();
            });
        }

        runJob(job) {
            if (this.busy.has(job.id) || job.running) return Promise.resolve();
            this.busy.add(job.id);
            this.flashes.delete(job.id);
            this.error = null;
            this.render();
            this.schedule();
            return this.request(this.config.urls.start + '/' + job.id, {})
                .catch(error => {
                    this.busy.delete(job.id);
                    this.flashes.set(job.id, { success: false, until: Date.now() + FLASH_MS });
                    this.showError(format(this.t.startFailed, { title: job.title, status: error.status || '–' }));
                    throw error;
                });
        }

        /** Stops a running job after confirmation; the next state shows the result. */
        cancelJob(job) {
            if (this.cancelling.has(job.id) || !window.confirm(format(this.t.confirmCancel, { title: job.title }))) return;
            this.cancelling.add(job.id);
            this.error = null;
            this.render();
            this.request(this.config.urls.cancel + '/' + job.id, {})
                .then(state => {
                    this.cancelling.delete(job.id);
                    this.applyState(state);
                })
                .catch(() => {
                    this.cancelling.delete(job.id);
                    this.showError(format(this.t.cancelFailed, { title: job.title }));
                });
        }

        /** Shows an error above the table long enough to read it. */
        showError(text) {
            this.error = { text: text, until: Date.now() + MESSAGE_MS };
            window.setTimeout(() => this.render(), MESSAGE_MS + 50);
            this.render();
        }

        async startRunAll() {
            const jobs = this.state.jobs.filter(job => job.enabled);
            if (!jobs.length || this.isLocked()) return;

            const segments = this.buildSegments(jobs);
            this.progress.hidden = false;
            for (let i = 0; i < jobs.length; i++) {
                const job = jobs[i];
                this.runAll = { index: i, total: jobs.length, jobId: job.id };
                this.message = format(this.t.step, { index: i + 1, total: jobs.length, title: job.title });
                segments[i].el.classList.add('is-active');
                const stopProgress = this.animateSegment(segments[i], job.estimatedMs);
                let result = null;
                const finished = this.waitForJob(job.id);
                finished.catch(() => { /* handled below */ });
                try {
                    await this.runJob(job);
                    result = await finished;
                } catch (error) {
                    // Dispatch failed or timed out: stop waiting for this job.
                    this.waiters = this.waiters.filter(waiter => waiter.jobId !== job.id);
                    this.message = format(this.t.stepFailed, { title: job.title, message: error.message });
                }
                stopProgress();
                const ok = Boolean(result && result.lastStatus === this.config.successStatus);
                if (!ok) {
                    if (result) this.message = format(this.t.stepFailed, { title: job.title, message: result.lastStatusLabel });
                }
                segments[i].fill.style.width = '100%';
                segments[i].el.classList.remove('is-active');
                segments[i].el.classList.add(ok ? 'is-done' : 'is-error');
            }

            this.runAll = null;
            this.message = this.t.done;
            this.render();
            window.setTimeout(() => {
                if (this.runAll) return;
                this.progress.hidden = true;
                this.message = '';
                this.render();
            }, FLASH_MS * 2);
        }

        sortJobs(ids) {
            this.request(this.config.urls.sort, { ids: ids })
                .then(state => this.applyState(state))
                .catch(() => this.refresh());
        }

        enableJob(job) {
            this.request(this.config.urls.enable + '/' + job.id, {})
                .then(state => this.applyState(state))
                .catch(() => this.refresh());
        }

        deleteJob(job) {
            if (this.isLocked() || !window.confirm(format(this.t.confirmDelete, { title: job.title }))) return;
            this.request(this.config.urls.delete + '/' + job.id, {})
                .then(state => this.applyState(state))
                .catch(() => this.refresh());
        }

        /* ---------- rendering ---------- */

        build() {
            this.runAllButton = el('button', {
                type: 'button',
                class: 'btn btn-primary scheduler-jobs__run-all',
                text: this.t.runAll,
                onclick: () => this.startRunAll(),
            });
            this.newButton = this.config.urls.create ? el('a', {
                class: 'btn btn-outline-primary font-icon-plus-circled cms-panel-link scheduler-jobs__new',
                href: this.config.urls.create,
                text: this.t.newJob,
            }) : null;
            if (this.newButton) {
                // Registered in the capture phase so the CMS panel loader never sees a locked click.
                this.newButton.addEventListener('click', event => {
                    if (!this.isLocked()) return;
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }, true);
            }
            this.segmentsHost = el('div', { class: 'scheduler-jobs__segments' });
            this.progress = el('div', { class: 'scheduler-jobs__progress', hidden: true }, [this.segmentsHost]);
            this.statusLine = el('div', { class: 'scheduler-jobs__message', role: 'status' });
            this.tbody = el('tbody');
            this.healthHost = el('div', { class: 'scheduler-jobs__health' });
            this.runnerInfo = el('div', { class: 'scheduler-jobs__runner-info' });

            const head = el('thead', {}, [el('tr', {}, [
                el('th', { class: 'scheduler-jobs__col-handle' }),
                el('th', { class: 'scheduler-jobs__col-icon' }),
                el('th', { text: this.t.colTask }),
                el('th', { text: this.t.colSchedule }),
                el('th', { text: this.t.colLastRun }),
                el('th', { text: this.t.colStatus }),
                el('th', { class: 'scheduler-jobs__col-actions' }),
            ])]);

            this.tbody.addEventListener('dragover', event => this.onDragOver(event));
            this.tbody.addEventListener('drop', event => event.preventDefault());

            this.root.appendChild(this.healthHost);
            this.root.appendChild(el('div', { class: 'scheduler-jobs__toolbar' }, [this.runAllButton, this.newButton]));
            this.root.appendChild(this.progress);
            this.root.appendChild(this.statusLine);
            this.root.appendChild(el('table', { class: 'table scheduler-jobs__table' }, [head, this.tbody]));
            this.root.appendChild(this.runnerInfo);
        }

        render() {
            const locked = this.isLocked();
            const jobs = this.state.jobs;
            this.root.classList.toggle('is-locked', locked);
            this.runAllButton.disabled = locked || !jobs.some(job => job.enabled);
            this.runAllButton.hidden = Boolean(this.runAll);
            if (this.newButton) {
                this.newButton.classList.toggle('disabled', locked);
                this.newButton.setAttribute('aria-disabled', locked ? 'true' : 'false');
            }
            const error = this.error && this.error.until > Date.now() ? this.error.text : '';
            this.statusLine.classList.toggle('is-error', Boolean(error));
            this.statusLine.textContent = error || this.message || (locked ? this.t.locked : (jobs.length && !jobs.some(job => job.enabled) ? this.t.noEnabled : ''));

            // Server-rendered HintFields; only replaced on change so a collapsed hint stays collapsed.
            const healthHtml = this.state.healthHtml || '';
            if (healthHtml !== this.healthHtml) {
                this.healthHtml = healthHtml;
                this.healthHost.innerHTML = healthHtml;
            }
            this.runnerInfo.textContent = this.state.runnerLastSeen
                ? format(this.t.runnerLastSeen, { date: this.formatDate(this.state.runnerLastSeen) })
                : '';

            this.tbody.replaceChildren(...(jobs.length
                ? jobs.map(job => this.renderRow(job, locked))
                : [el('tr', {}, [el('td', { colspan: '7', class: 'scheduler-jobs__empty', text: this.t.noJobs })])]));
        }

        renderRow(job, locked) {
            const row = el('tr', {
                'data-id': String(job.id),
                class: [
                    'scheduler-jobs__row',
                    job.enabled ? '' : 'is-disabled',
                    this.runAll && this.runAll.jobId === job.id ? 'is-active' : '',
                    job.running ? 'is-running' : '',
                ].join(' ').trim(),
            });
            row.addEventListener('dragstart', event => this.onDragStart(event, row));
            row.addEventListener('dragend', () => this.onDragEnd(row));

            const handle = el('span', {
                class: 'scheduler-jobs__handle' + (locked || !job.canEdit ? ' is-disabled' : ''),
                title: this.t.drag,
                'aria-hidden': 'true',
            });
            handle.addEventListener('mousedown', () => {
                if (!this.isLocked() && job.canEdit) row.draggable = true;
            });
            handle.addEventListener('mouseup', () => { row.draggable = false; });

            row.append(
                el('td', { class: 'scheduler-jobs__col-handle' }, [handle]),
                el('td', { class: 'scheduler-jobs__col-icon' }, [this.renderIcon(job)]),
                el('td', { class: 'scheduler-jobs__col-task' }, [
                    el('span', { class: 'scheduler-jobs__title', text: job.title }),
                    this.renderStateBadge(job),
                    job.description ? el('small', { class: 'scheduler-jobs__description', text: job.description }) : null,
                    this.renderAutoDisabled(job),
                ]),
                el('td', { class: 'scheduler-jobs__col-schedule', title: job.cron }, [
                    el('span', { text: job.schedule }),
                    job.nextRun ? el('small', { text: format(this.t.nextRun, { date: this.formatDate(job.nextRun) }) }) : null,
                    job.skipOnHolidays ? el('small', { text: this.t.skipHolidays }) : null,
                ]),
                el('td', { class: 'scheduler-jobs__col-last-run' }, [
                    el('span', { text: job.lastRunAt ? this.formatDate(job.lastRunAt) : this.t.never }),
                    job.lastRunAt && job.lastDurationMs ? el('small', { text: this.formatDuration(job.lastDurationMs) }) : null,
                ]),
                el('td', { class: 'scheduler-jobs__col-status' }, [this.renderStatus(job)]),
                el('td', { class: 'scheduler-jobs__col-actions' }, this.renderActions(job, locked)),
            );
            return row;
        }

        renderStateBadge(job) {
            if (job.enabled) return null;
            if (!job.autoDisabledAt) return el('span', { class: 'scheduler-jobs__badge', text: this.t.disabled });
            return el('span', {
                class: 'scheduler-jobs__badge is-error',
                title: job.lastMessage || null,
                text: this.t.autoDisabled,
            });
        }

        /** Why the scheduler disabled the job, with a button to switch it back on. */
        renderAutoDisabled(job) {
            if (job.enabled || !job.autoDisabledAt) return null;
            return el('div', { class: 'scheduler-jobs__auto-disabled' }, [
                el('small', {
                    text: format(this.t.autoDisabledInfo, {
                        count: job.consecutiveFailures,
                        date: this.formatDate(job.autoDisabledAt),
                    }),
                }),
                job.canEdit ? el('button', {
                    type: 'button',
                    class: 'btn btn-sm btn-outline-primary scheduler-jobs__enable',
                    text: this.t.enable,
                    onclick: () => this.enableJob(job),
                }) : null,
            ]);
        }

        renderIcon(job) {
            const holder = el('span', { class: 'scheduler-jobs__icon' });
            if (job.color) holder.style.color = job.color;
            if (job.icon && job.icon.type === 'class') {
                holder.appendChild(el('span', { class: job.icon.value, 'aria-hidden': 'true' }));
            } else if (job.icon && job.icon.type === 'url') {
                holder.appendChild(el('img', { src: job.icon.value, alt: '' }));
            } else {
                holder.appendChild(defaultIcon());
            }
            return holder;
        }

        renderStatus(job) {
            if (job.running || this.busy.has(job.id)) {
                // Short text, so that the columns and the stop button stay where they are.
                return el('span', {
                    class: 'scheduler-jobs__status is-running',
                    title: job.runningSince ? format(this.t.runningSince, { date: this.formatDate(job.runningSince) }) : null,
                }, [el('span', { class: 'scheduler-jobs__spinner', 'aria-hidden': 'true' }), this.t.running]);
            }
            if (!job.lastStatus) return el('span', { class: 'scheduler-jobs__status', text: '—' });
            const ok = job.lastStatus === this.config.successStatus;
            return el('span', {
                class: 'scheduler-jobs__status ' + (ok ? 'is-success' : 'is-error'),
                title: job.lastMessage || null,
                text: job.lastStatusLabel,
            });
        }

        renderActions(job, locked) {
            const flash = this.flashes.get(job.id);
            const flashing = flash && flash.until > Date.now();
            const busy = job.running || this.busy.has(job.id);
            const runButton = busy ? this.renderCancelButton(job) : el('button', {
                type: 'button',
                class: 'scheduler-jobs__action scheduler-jobs__run'
                    + (flashing ? (flash.success ? ' is-success' : ' is-error') : ''),
                title: this.t.runNow,
                'aria-label': this.t.runNow,
                disabled: Boolean(this.runAll) || !job.canEdit,
                onclick: () => this.runJob(job).catch(() => {}),
            }, [actionIcon(flashing ? (flash.success ? 'success' : 'error') : 'run')]);
            const editLink = job.canEdit ? el('a', {
                class: 'scheduler-jobs__action font-icon-edit cms-panel-link',
                href: job.editUrl,
                title: this.t.edit,
                'aria-label': this.t.edit,
            }) : null;
            const deleteButton = job.canDelete ? el('button', {
                type: 'button',
                class: 'scheduler-jobs__action scheduler-jobs__delete font-icon-trash-bin',
                title: this.t.delete,
                'aria-label': this.t.delete,
                disabled: locked,
                onclick: () => this.deleteJob(job),
            }) : null;
            return [runButton, editLink, deleteButton];
        }

        /** Takes the place of the run button while the job runs. Disabled until the server has confirmed the start. */
        renderCancelButton(job) {
            return el('button', {
                type: 'button',
                class: 'scheduler-jobs__action scheduler-jobs__cancel',
                title: this.t.cancel,
                'aria-label': this.t.cancel,
                disabled: !job.running || !job.canEdit || this.cancelling.has(job.id),
                onclick: () => this.cancelJob(job),
            }, [actionIcon('cancel')]);
        }

        buildSegments(jobs) {
            this.segmentsHost.replaceChildren();
            return jobs.map(job => {
                const fill = el('div', { class: 'scheduler-jobs__fill' });
                fill.style.background = job.color || '';
                const segment = el('div', { class: 'scheduler-jobs__segment', title: job.title }, [fill]);
                segment.style.flex = String(Math.max(1, job.estimatedMs));
                this.segmentsHost.appendChild(segment);
                return { el: segment, fill: fill };
            });
        }

        animateSegment(segment, estimatedMs) {
            const started = Date.now();
            const timer = window.setInterval(() => {
                const percent = Math.min(PROGRESS_CAP_PERCENT, ((Date.now() - started) / Math.max(500, estimatedMs)) * 100);
                segment.fill.style.width = percent + '%';
            }, PROGRESS_TICK_MS);
            return () => window.clearInterval(timer);
        }

        formatDate(iso) {
            const date = new Date(iso);
            return isNaN(date.getTime()) ? iso : this.dateFormat.format(date);
        }

        formatDuration(ms) {
            if (ms < 1000) return ms + ' ms';
            const seconds = ms / 1000;
            if (seconds < 60) return seconds.toFixed(seconds < 10 ? 1 : 0) + ' s';
            return Math.floor(seconds / 60) + ' min ' + Math.round(seconds % 60) + ' s';
        }

        /* ---------- drag & drop ---------- */

        onDragStart(event, row) {
            if (!row.draggable || this.isLocked()) {
                event.preventDefault();
                return;
            }
            this.dragging = { row: row, order: this.currentOrder() };
            row.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', row.dataset.id);
        }

        onDragOver(event) {
            if (!this.dragging) return;
            event.preventDefault();
            const target = event.target.closest('tr.scheduler-jobs__row');
            if (!target || target === this.dragging.row) return;
            const rect = target.getBoundingClientRect();
            const after = event.clientY > rect.top + rect.height / 2;
            target.parentNode.insertBefore(this.dragging.row, after ? target.nextSibling : target);
        }

        onDragEnd(row) {
            row.draggable = false;
            row.classList.remove('is-dragging');
            if (!this.dragging) return;
            const before = this.dragging.order.join(',');
            this.dragging = null;
            const order = this.currentOrder();
            if (order.join(',') !== before && !this.isLocked()) {
                this.sortJobs(order);
            } else {
                this.render();
            }
        }

        currentOrder() {
            return Array.from(this.tbody.querySelectorAll('tr[data-id]')).map(tr => parseInt(tr.dataset.id, 10));
        }
    }

    function init(root) {
        if (root.dataset.schedulerJobsInit === '1') return;
        root.dataset.schedulerJobsInit = '1';
        let config;
        try {
            config = JSON.parse(root.getAttribute('data-scheduler-jobs') || '{}');
        } catch (e) {
            return;
        }
        root.replaceChildren();
        new JobsWidget(root, config);
    }

    function scan(scope) {
        if (scope.matches && scope.matches('[data-scheduler-jobs]')) init(scope);
        if (scope.querySelectorAll) scope.querySelectorAll('[data-scheduler-jobs]').forEach(init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => scan(document));
    } else {
        scan(document);
    }

    new MutationObserver(mutations => {
        mutations.forEach(m => m.addedNodes.forEach(node => {
            if (node.nodeType === 1) scan(node);
        }));
    }).observe(document.body, { childList: true, subtree: true });
})();
