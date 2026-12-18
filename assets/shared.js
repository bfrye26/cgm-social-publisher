(function (wp) {
    'use strict';

    function RecallControls({ id, onUpdate }) {
        const { createElement: e, useState: state, useEffect: effect } = wp.element;
        const { Button } = wp.components;
        const [data, set] = state(null);
        const [busy, wait] = state(false);
        const [error, fail] = state('');
        const path = '/cgm-sp/v1/posts/' + id;
        const initial = () => wp.apiFetch({ path });

        effect(() => {
            let live = true;
            let timer;
            async function poll() {
                try {
                    const next = await initial();
                    if (!live) return;
                    set(next);
                    if (['queued', 'running', 'retry'].includes(next.recall?.state)) {
                        timer = setTimeout(poll, 4000);
                    }
                } catch (err) {
                    if (live) fail(err.message);
                }
            }
            poll();
            return () => {
                live = false;
                clearTimeout(timer);
            };
        }, [id, busy]);

        if (!data) return error ? e('p', { role: 'alert' }, error) : null;
        const info = data.recall;
        if (!info || !data.permissions?.recall) return null;

        async function run(action, question) {
            if (!window.confirm(question)) return;
            wait(true);
            fail('');
            try {
                const updated = await wp.apiFetch({
                    path: path + '/actions',
                    method: 'POST',
                    data: { action, confirm: true, revision: Number(data.state?.revision || 0) },
                });
                set(updated);
                if (onUpdate) onUpdate(updated);
            } catch (err) {
                fail(err.message);
            } finally {
                wait(false);
            }
        }

        const button = (label, action, question) =>
            e(Button, { disabled: busy, isDestructive: action === 'recall', variant: 'secondary', onClick: () => run(action, question) }, label);

        if (!info.can_recall && info.state === 'none') return null;

        const statusCopy = {
            none: 'Applies to social posts managed by this plugin.',
            queued: 'Queued. Social distribution is frozen.',
            running: 'Verifying each network. Distribution is frozen.',
            retry: 'Waiting for another check. Verify urgent posts directly.',
            confirm: 'Review the published posts below. Distribution is frozen.',
            manual: 'Immediate manual cleanup required. Check each network.',
            complete: 'Recall processing finished. Check each result, including skipped posts.',
            replacement: 'Replacement drafts require explicit approval.',
            dismissed: 'Recall declined. Existing posts may still be live.',
        };

        return e(
            'section',
            { style: { padding: '12px', border: '1px solid #b85454', borderRadius: '8px', marginBlock: '12px' } },
            e('strong', {}, 'Emergency social recall'),
            e('p', { 'aria-live': 'polite' }, statusCopy[info.state] || ''),
            info.state !== 'none' &&
                e(
                    'ul',
                    {},
                    ...(info.rows || []).map((r, i) =>
                        e(
                            'li',
                            { key: i },
                            (r.platforms?.length ? r.platforms.join(', ') : r.platform) +
                                ' · ' +
                                r.state +
                                (r.message ? ' · ' + r.message : '')
                        )
                    )
                ),
            error && e('p', { role: 'alert' }, error),
            e(
                'div',
                { style: { display: 'flex', flexWrap: 'wrap', gap: 8 } },
                info.can_recall &&
                    button(
                        'Recall social posts',
                        'recall',
                        'Remove ALL managed posts for this article, including older occurrences outside the automatic window? This cannot be undone. Pending schedules will also be cancelled.'
                    ),
                info.state === 'confirm' && button('Keep live posts', 'dismiss_recall', 'Leave published social posts online?'),
                info.state === 'manual' &&
                    button(
                        'Confirm manual cleanup',
                        'resolve_recall',
                        'Have you verified every affected account and manually removed all outstanding posts and schedules? This records your confirmation.'
                    ),
                info.can_prepare &&
                    data.permissions.schedule &&
                    button('Prepare replacement', 'prepare_replacement', 'Prepare a new distribution for editorial approval?'),
                info.state === 'replacement' &&
                    !Number(data.state?.approved) &&
                    data.permissions.approve &&
                    button('Approve replacement', 'approve', 'Approve this saved version for publication when verified?')
            )
        );
    }

    window.CGMSPShared = { RecallControls };
})(window.wp);
