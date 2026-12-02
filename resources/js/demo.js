// Live widgets of the demo page. The server does all the work on real locks and returns a trace;
// this file only draws what came back.

const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const ACTOR_COLORS = { A: 'var(--a)', B: 'var(--b)', C: 'var(--c)' };

async function call(url, { method = 'POST', body } = {}) {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
        },
        body: body ? JSON.stringify(body) : undefined,
    });

    if (response.status === 429) {
        throw new Error('Too many clicks: wait a minute and try again.');
    }

    if (!response.ok) {
        throw new Error(`The server answered ${response.status}.`);
    }

    return response.json();
}

function el(tag, attrs = {}, ...children) {
    const node = document.createElement(tag);

    for (const [key, value] of Object.entries(attrs)) {
        if (key === 'class') node.className = value;
        else if (key === 'style') node.style.cssText = value;
        else node.setAttribute(key, value);
    }

    for (const child of children.flat()) {
        if (child !== null && child !== undefined && child !== false) {
            node.append(child instanceof Node ? child : document.createTextNode(String(child)));
        }
    }

    return node;
}

function setStatus(node, text, busy = false) {
    node.textContent = text;
    node.classList.toggle('busy', busy);
}

function selectToggle(container, attribute, value) {
    container.querySelectorAll(`[${attribute}]`).forEach((option) => {
        option.classList.toggle('on', option.getAttribute(attribute) === value);
    });
}

function short(owner) {
    return owner.length > 8 ? `${owner.slice(0, 6)}…` : owner;
}

/* ----------------------------------------------------------------- Lock lab */

function lockLab(root) {
    const url = root.dataset.url;
    const runButton = root.querySelector('[data-lab-run]');
    const nextButton = root.querySelector('[data-lab-next]');
    const status = root.querySelector('[data-lab-status]');
    const stepper = root.querySelector('[data-lab-stepper]');
    let scenario = 'stolen';
    let trace = null;
    let step = 0;

    function reset() {
        trace = null;
        step = 0;
        stepper.replaceChildren();
        nextButton.disabled = true;

        for (const side of ['laravel', 'bound', 'ours']) {
            root.querySelector(`[data-lab-log="${side}"]`).replaceChildren(
                el('div', { class: 'empty' }, 'Press ', el('b', {}, 'Run the scenario'), '.'),
            );
            root.querySelector(`[data-lab-row="${side}"]`).replaceChildren(el('div', { class: 'hd' }, 'lock row'), '—');
            root.querySelector(`[data-lab-verdict="${side}"]`).hidden = true;
        }

        root.querySelectorAll('[data-lab-intro]').forEach((intro) => {
            intro.hidden = intro.dataset.labIntro !== scenario;
        });
    }

    function renderRow(side, row) {
        const box = root.querySelector(`[data-lab-row="${side}"]`);
        const head = el('div', { class: 'hd' }, 'lock row in cache_locks');

        if (!row) {
            box.replaceChildren(head, el('span', { class: 'gone' }, 'no row'), ' : nobody holds the lock');

            return;
        }

        const expires = row.expiresIn > 0 ? `expires in ${formatSeconds(row.expiresIn)}` : 'expired';
        box.replaceChildren(head, `${row.key}`, el('br'), 'owner ', el('b', {}, short(row.owner)), ` · ${expires}`);
    }

    function render() {
        const steps = trace.steps;

        stepper.replaceChildren(
            ...steps.flatMap((s, index) => [
                ...(index > 0 ? [el('div', { class: `lnk ${index <= step ? 'on' : ''}` })] : []),
                el('div', { class: `dot ${index <= step ? 'on' : ''}`, title: s.label }, index + 1),
            ]),
        );

        for (const side of ['laravel', 'bound', 'ours']) {
            const log = root.querySelector(`[data-lab-log="${side}"]`);
            log.replaceChildren(
                ...steps.slice(0, step + 1).map((s, index) => {
                    const entry = s[side];

                    return el(
                        'div',
                        { class: `logline ${entry.tone} ${index < step ? 'old' : ''}` },
                        el('span', { class: 'who', style: `background:${ACTOR_COLORS[entry.actor]}` }, entry.actor),
                        el('div', {}, el('div', {}, s.label), el('div', { class: 'call' }, entry.call), el('div', { class: 'txt' }, entry.text)),
                    );
                }),
            );

            renderRow(side, steps[step][side].row);

            const verdict = root.querySelector(`[data-lab-verdict="${side}"]`);
            const last = step === steps.length - 1;
            verdict.hidden = !last;

            if (last) {
                const good = steps[steps.length - 1][side].tone === 'good';
                verdict.className = `verdict ${good ? 'good' : 'bad'}`;
                verdict.textContent = `${good ? '✓' : '✗'} ${trace.verdict[side]}`;
            }
        }

        nextButton.disabled = step >= steps.length - 1;
        setStatus(status, `Step ${step + 1} of ${steps.length}`);
    }

    runButton.addEventListener('click', async () => {
        reset();
        runButton.disabled = true;
        setStatus(status, `Running on real locks, about ${trace?.leaseSeconds ?? 3} s of waiting…`, true);

        try {
            trace = await call(url.replace('__s__', scenario));
            render();
        } catch (error) {
            setStatus(status, error.message);
        } finally {
            runButton.disabled = false;
            runButton.textContent = 'Run it again';
        }
    });

    nextButton.addEventListener('click', () => {
        if (trace && step < trace.steps.length - 1) {
            step += 1;
            render();
        }
    });

    root.querySelectorAll('[data-scenario]').forEach((option) => {
        option.addEventListener('click', () => {
            scenario = option.dataset.scenario;
            selectToggle(root, 'data-scenario', scenario);
            runButton.textContent = 'Run the scenario';
            setStatus(status, '');
            reset();
        });
    });
}

function formatSeconds(seconds) {
    if (seconds >= 3600) return `${Math.round(seconds / 3600)} h`;
    if (seconds >= 120) return `${Math.round(seconds / 60)} min`;

    return `${seconds} s`;
}

/* --------------------------------------------------------------------- Race */

function race(root) {
    const url = root.dataset.url;
    const runButton = root.querySelector('[data-race-run]');
    const status = root.querySelector('[data-race-status]');
    let mode = 'per-server';

    function host(name, lines, result, tone) {
        return el(
            'div',
            { class: 'host' },
            el('h5', {}, `host ${name}`, el('span', { style: `color:${tone === 'skip' ? '#64748b' : 'var(--ours)'}` }, '●')),
            ...lines.map((line) => el('div', { class: 'line' }, line)),
            el('div', { class: `result ${tone === 'skip' ? 'skip' : 'win'}`, style: tone === 'bad' ? 'background:var(--lara)' : '' }, result),
        );
    }

    function verdict(side, good, html) {
        const box = root.querySelector(`[data-race-verdict="${side}"]`);
        box.hidden = false;
        box.style.cssText = good ? 'background:var(--ours-bg);color:#047857' : 'background:var(--lara-bg);color:#b42318';
        box.innerHTML = html;
    }

    function render(result) {
        const laravelHosts = Object.entries(result.laravel.hosts);
        const laravelRuns = laravelHosts.filter(([, h]) => h.result === 'ran').length;

        root.querySelector('[data-race-store="laravel"]').textContent = `on the ${result.laravel.store} store`;
        root.querySelector('[data-race-hosts="laravel"]').replaceChildren(
            ...laravelHosts.map(([name, h]) => host(name, h.lines, h.result, h.result === 'ran' ? (laravelRuns > 1 ? 'bad' : 'win') : 'skip')),
        );
        verdict(
            'laravel',
            laravelRuns === 1,
            laravelRuns > 1
                ? '<b>✗ ran on both hosts, no error.</b> Each host locked its own copy.'
                : '<b>✓ ran once.</b> With a shared store, Laravel gets this right.',
        );

        const ours = root.querySelector('[data-race-hosts="ours"]');
        root.querySelector('[data-race-store="ours"]').textContent = `on the ${result.ours.store} store`;

        if (result.ours.bootError) {
            ours.replaceChildren(
                el(
                    'div',
                    { class: 'host', style: 'display:flex;flex-direction:column;justify-content:center;text-align:center;grid-column:1/-1;min-height:126px' },
                    el('div', { style: 'font-size:22px' }, '⛔'),
                    el('div', { class: 'line err' }, result.ours.bootError),
                ),
            );
            verdict('ours', true, '<b>✓ refuses to start.</b> A misconfiguration is loud, not a silent double run.');

            return;
        }

        const ourHosts = Object.entries(result.ours.hosts);
        const ourRuns = ourHosts.filter(([, h]) => h.result === 'Succeeded').length;
        ours.replaceChildren(
            ...ourHosts.map(([name, h]) => host(name, h.lines, h.result, h.result === 'Succeeded' ? (ourRuns > 1 ? 'bad' : 'win') : 'skip')),
        );
        verdict(
            'ours',
            ourRuns === 1,
            ourRuns === 1 ? `<b>✓ ran once.</b> One host claimed the ${result.minute} slot; the other skipped.` : `<b>${ourRuns} runs.</b> Unexpected: see the log lines.`,
        );
    }

    root.querySelectorAll('[data-mode]').forEach((option) => {
        option.addEventListener('click', () => {
            mode = option.dataset.mode;
            selectToggle(root, 'data-mode', mode);
        });
    });

    runButton.addEventListener('click', async () => {
        runButton.disabled = true;
        setStatus(status, 'Starting the host processes…', true);

        try {
            render(await call(url, { body: { mode } }));
            setStatus(status, mode === 'shared' ? 'Shared store: both sides ran once.' : 'Now try the shared store.');
        } catch (error) {
            setStatus(status, error.message);
        } finally {
            runButton.disabled = false;
        }
    });
}

/* --------------------------------------------------------------- Run twice */

function runTwice(root) {
    const startUrl = root.dataset.startUrl;
    const showUrl = root.dataset.showUrl;
    const lease = Number(root.dataset.lease);
    const runs = root.querySelector('[data-slow-runs]');
    const runButton = root.querySelector('[data-slow-run]');
    const status = root.querySelector('[data-slow-status]');
    let count = 0;

    function row(number) {
        const progress = el('i', { style: 'width:0%' });
        const leaseBar = el('i', { style: 'left:0;width:0%' });
        const meta = el('div', { class: 'meta' }, 'starting…');
        const badge = el('span', { class: 'result win', style: 'margin:0;background:var(--a)' }, 'starting…');
        const color = ['var(--a)', 'var(--b)', 'var(--c)'][(number - 1) % 3];

        const node = el(
            'div',
            { class: 'rtrun' },
            el('b', { style: `color:${color}` }, `run ${number}`),
            el('div', {}, el('div', { class: 'prog' }, progress), el('div', { class: 'lease' }, leaseBar), meta),
            badge,
        );

        return { node, progress, leaseBar, meta, badge };
    }

    function update(view, state) {
        const seconds = state.seconds;
        view.progress.style.width = `${(100 * state.progress) / seconds}%`;

        const remaining = state.leaseExpiresAt ? Math.max(0, (Date.parse(state.leaseExpiresAt) - Date.parse(state.now)) / 1000) : 0;
        view.leaseBar.style.width = `${Math.min(100, (100 * remaining) / lease)}%`;

        if (state.result === 'Skipped') {
            view.progress.style.width = '0%';
            view.meta.textContent = 'task:demo.slow is held by your earlier run → not started';
            view.badge.className = 'result skip';
            view.badge.style.cssText = 'margin:0';
            view.badge.textContent = 'Skipped';

            return true;
        }

        if (state.result) {
            view.meta.textContent = `done after ${seconds} s · lease renewed ${state.progress}× · lock released`;
            view.leaseBar.style.width = '0%';
            view.badge.className = 'result win';
            view.badge.style.cssText = `margin:0;${state.result === 'Succeeded' ? '' : 'background:var(--lara)'}`;
            view.badge.textContent = state.result;

            return true;
        }

        view.meta.textContent = `task ${state.progress}/${seconds} s · lease renewed ${state.progress}×${state.leaseExpiresAt ? `, expires in ${Math.round(remaining)} s` : ''}`;
        view.badge.textContent = 'running…';

        return false;
    }

    async function poll(view, runId) {
        for (let attempt = 0; attempt < 60; attempt++) {
            await new Promise((resolve) => setTimeout(resolve, 700));

            try {
                if (update(view, await call(showUrl.replace('__id__', runId), { method: 'GET' }))) return;
            } catch {
                // keep polling; a missed answer is not fatal
            }
        }
    }

    runButton.addEventListener('click', async () => {
        runButton.disabled = true;

        try {
            const { runId } = await call(startUrl);

            if (count === 0) runs.replaceChildren();
            count += 1;

            const view = row(count);
            runs.append(view.node);
            runButton.textContent = 'Run it again';
            setStatus(status, count === 1 ? 'Now press it again while run 1 is still going.' : '');
            poll(view, runId);
        } catch (error) {
            setStatus(status, error.message);
        } finally {
            runButton.disabled = false;
        }
    });
}

/* -------------------------------------------------------------- Code tabs */

function codeTabs(root) {
    root.querySelectorAll('[data-tab]').forEach((button) => {
        button.addEventListener('click', () => {
            root.querySelectorAll('[data-tab]').forEach((other) => other.classList.toggle('on', other === button));
            root.querySelectorAll('[data-pane]').forEach((pane) => {
                pane.hidden = pane.dataset.pane !== button.dataset.tab;
            });
        });
    });
}

document.querySelectorAll('[data-tabs]').forEach(codeTabs);
document.querySelectorAll('[data-lab]').forEach(lockLab);
document.querySelectorAll('[data-race]').forEach(race);
document.querySelectorAll('[data-slow]').forEach(runTwice);
