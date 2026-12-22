(function (wp, config) {
    'use strict';

    const mount = document.getElementById('cgm-sp');
    if (!mount || !wp || !wp.element || !wp.apiFetch) return;

    const { createElement: h, Fragment, useEffect, useRef, useState } = wp.element;
    const { Modal, Spinner } = wp.components || {};
    const __ = wp.i18n ? wp.i18n.__ : (message) => message;
    const t = (message) => __(message, 'cgm-social-publisher');
    const zone = config.timezone || 'UTC';
    const caps = config.caps || {};
    const postTypes = config.postTypes || {};
    const nexusAvailable = !!config.nexus;
    const pages = [
        { id: 'overview', title: 'Overview', icon: 'dashboard', group: 'Publishing' },
        { id: 'calendar', title: 'Calendar', icon: 'calendar-alt', group: 'Publishing' },
        { id: 'queue', title: 'Publishing Queue', icon: 'list-view', group: 'Publishing' },
        { id: 'upcoming', title: 'Upcoming Releases', icon: 'clock', group: 'Publishing' },
        { id: 'accounts', title: 'Social Accounts', icon: 'share', group: 'Configuration', cap: 'accounts' },
        { id: 'rules', title: 'Publishing Rules', icon: 'filter', group: 'Configuration', cap: 'rules' },
        { id: 'templates', title: 'Templates', icon: 'media-text', group: 'Configuration', cap: 'templates' },
        { id: 'ai', title: 'AI Configuration', icon: 'lightbulb', group: 'Configuration', cap: 'credentials' },
        { id: 'logs', title: 'Logs', icon: 'editor-ul', group: 'Administration' },
        { id: 'diagnostics', title: 'Diagnostics', icon: 'heartbeat', group: 'Administration', cap: 'diagnostics' },
        { id: 'settings', title: 'Settings', icon: 'admin-generic', group: 'Administration', cap: 'credentials' },
    ];
    const modeOptions = [
        ['verified', 'Verified draft'], ['direct', 'Direct'], ['delayed', 'Delayed'], ['manual', 'Manual approval'],
    ];
    const stateOptions = [
        ['draft', 'Draft'], ['pending', 'Pending'], ['scheduled', 'Scheduled'], ['publishing', 'Publishing'],
        ['published', 'Published'], ['failed', 'Failed'], ['conflict', 'Conflict'], ['cancelled', 'Cancelled'], ['blocked', 'Blocked'], ['awaiting_approval', 'Awaiting approval'], ['unknown', 'Unknown'],
    ];
    const actionTitles = {
        approve: 'Approve', cancel: 'Cancel publishing', retry: 'Retry delivery', sync: 'Sync status',
        schedule: 'Schedule social release', enroll: 'Enroll', redistribute: 'Redistribute',
        resolve_wp: 'Use WordPress version', resolve_remote: 'Keep remote version',
    };
    const confirmCopy = {
        cancel: 'Cancel the selected social releases? This changes their publishing state.',
        redistribute: 'Redistribute to the matching social destinations? Existing published social posts may remain visible.',
        resolve_wp: 'Use the WordPress version to resolve this conflict? The remote caption may be replaced.',
        resolve_remote: 'Use the remote version to resolve this conflict? The current remote post will be preserved.',
    };

    function request(path, method = 'GET', data, signal) {
        return wp.apiFetch({ path: '/cgm-sp/v1' + path, method, data, signal });
    }

    function withQuery(path, values) {
        const params = new URLSearchParams();
        Object.keys(values).forEach((key) => {
            if (values[key] !== '' && values[key] !== null && values[key] !== undefined) params.set(key, values[key]);
        });
        const query = params.toString();
        return query ? path + '?' + query : path;
    }

    function useRequest(path) {
        const [result, setResult] = useState({ data: null, error: '', loading: !!path });
        const [revision, setRevision] = useState(0);
        useEffect(() => {
            if (!path) return;
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            let active = true;
            setResult((old) => ({ data: old.data, error: '', loading: true }));
            request(path, 'GET', undefined, controller && controller.signal).then((data) => {
                if (active) setResult({ data, error: '', loading: false });
            }).catch((error) => {
                if (active) setResult({ data: null, error: errorMessage(error), loading: false });
            });
            return () => {
                active = false;
                if (controller) controller.abort();
            };
        }, [path, revision]);
        return { ...result, reload: () => setRevision((old) => old + 1) };
    }

    function errorMessage(error) {
        if (error && error.message) return error.message;
        return t('The request could not be completed. Try again.');
    }

    function list(value) {
        return Array.isArray(value) ? value : [];
    }

    function phrase(value) {
        const text = String(value || '').replace(/[_-]+/g, ' ');
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
    }

    function formatPlatforms(row) {
        if (!row) return '';
        return list(row.platforms_list || row.platforms).map(phrase).join(', ') || phrase(row.platform);
    }

    function items(data) {
        return list(Array.isArray(data) ? data : data && data.items);
    }

    function putSetting(model, field, value) {
        model.setValue((current) => ({ ...current, [field]: value }));
    }

    function Icon({ name }) {
        return h('span', { className: 'dashicons dashicons-' + name, 'aria-hidden': true });
    }

    function Button({ children, primary, icon, className = '', ...props }) {
        return h('button', { type: 'button', ...props, className: 'cgms-button ' + (primary ? 'cgms-button-primary ' : '') + className },
            icon && h(Icon, { name: icon }), children);
    }

    function Text({ label, help, value, onChange, multiline, ...props }) {
        const inputProps = { ...props, value: value == null ? '' : value, onChange: (event) => onChange(event.target.value) };
        return h('label', { className: 'cgms-field' },
            h('span', null, label),
            multiline ? h('textarea', { rows: 4, ...inputProps }) : h('input', inputProps),
            help && h('small', null, help));
    }

    function NumberField({ value, onChange, ...props }) {
        return h(Text, {
            type: 'number', min: 0, ...props, value,
            onChange: (input) => onChange(input === '' ? '' : Number(input)),
        });
    }

    function Select({ label, help, value, onChange, options, ...props }) {
        return h('label', { className: 'cgms-field' },
            h('span', null, label),
            h('select', { ...props, value: value == null ? '' : value, onChange: (event) => onChange(event.target.value) },
                options.map(([key, title]) => h('option', { key, value: key }, t(title)))),
            help && h('small', null, help));
    }

    function Check({ label, help, checked, onChange, ...props }) {
        return h('label', { className: 'cgms-check' },
            h('input', { ...props, type: 'checkbox', checked: !!checked, onChange: (event) => onChange(event.target.checked) }),
            h('span', null, label, help && h('small', null, help)));
    }

    function Notice({ children, type = 'info' }) {
        return h('div', { className: 'cgms-notice cgms-notice-' + type, role: type === 'error' ? 'alert' : 'status' },
            h(Icon, { name: type === 'success' ? 'yes-alt' : type === 'error' || type === 'warning' ? 'warning' : 'info-outline' }),
            h('div', null, children));
    }

    function Panel({ title, description, tools, children, className = '' }) {
        return h('section', { className: 'cgms-panel ' + className },
            (title || tools) && h('header', { className: 'cgms-panel-head' },
                h('div', null, title && h('h2', null, title), description && h('p', null, description)), tools),
            children);
    }

    function Empty({ title, description, action, icon = 'info-outline' }) {
        return h('div', { className: 'cgms-empty' }, h(Icon, { name: icon }), h('h3', null, title),
            description && h('p', null, description), action);
    }

    function Loading() {
        return h('div', { className: 'cgms-loading', role: 'status' }, Spinner && h(Spinner), t('Loading…'));
    }

    function LoadState({ query, children }) {
        if (query.loading && !query.data) return h(Loading);
        if (query.error) return h(Notice, { type: 'error' }, query.error, ' ', h(Button, { onClick: query.reload }, t('Try again')));
        return query.data == null ? null : children(query.data);
    }

    function Badge({ status }) {
        const key = String(status || 'unknown').toLowerCase();
        return h('span', { className: 'cgms-badge', 'data-status': key }, t(phrase(status || 'unknown')));
    }

    function DataTable({ columns, rows, render, label, rowKey }) {
        return h('div', { className: 'cgms-table-scroll', tabIndex: 0, 'aria-label': label },
            h('table', { className: 'cgms-table', 'aria-label': label },
                h('thead', null, h('tr', null, columns.map((column, index) => h('th', { key: index, scope: 'col' }, column)))),
                h('tbody', null, rows.map((row, index) => h('tr', { key: rowKey ? rowKey(row) : row.id || index },
                    render(row, index).map((cell, col) => h('td', { key: col }, cell)))))));
    }

    function Paginate({ data, page, onPage }) {
        const total = Number(data.total || 0);
        const pagesCount = Math.max(1, Number(data.total_pages) || Math.ceil(total / (data.per_page || 25)));
        return h('div', { className: 'cgms-pagination' },
            h('span', { role: 'status' }, total.toLocaleString() + ' ' + t(total === 1 ? 'result' : 'results')),
            h('div', null,
                h(Button, { icon: 'arrow-left-alt2', disabled: page <= 1, 'aria-label': t('Previous page'), onClick: () => onPage(page - 1) }),
                h('span', null, page + ' / ' + pagesCount),
                h(Button, { icon: 'arrow-right-alt2', disabled: page >= pagesCount, 'aria-label': t('Next page'), onClick: () => onPage(page + 1) })));
    }

    function download(name, data) {
        const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = name;
        document.body.append(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function utcDate(value) {
        if (!value) return null;
        const text = String(value).trim().replace(' ', 'T');
        const date = new Date(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/.test(text) ? text + 'Z' : text);
        return Number.isNaN(date.valueOf()) ? null : date;
    }

    function zoneParts(date) {
        const offset = /^([+-])(\d{1,2})(?::?(\d{2}))?$/.exec(zone);
        let options = { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
        if (offset) {
            const minutes = Number(offset[2]) * 60 + Number(offset[3] || 0);
            date = new Date(date.getTime() + (offset[1] === '-' ? -minutes : minutes) * 60000);
            options = { ...options, timeZone: 'UTC' };
        }
        let formatter;
        try {
            formatter = new Intl.DateTimeFormat('en-CA', options);
        } catch (error) {
            formatter = new Intl.DateTimeFormat('en-CA', { ...options, timeZone: 'UTC' });
        }
        return Object.fromEntries(formatter.formatToParts(date).map((part) => [part.type, part.value]));
    }

    function localInput(date) {
        const parts = zoneParts(date);
        return parts.year + '-' + parts.month + '-' + parts.day + 'T' + parts.hour + ':' + parts.minute;
    }

    function localToUtc(value) {
        if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) return null;
        const desired = new Date(value + 'Z').valueOf();
        if (Number.isNaN(desired)) return null;
        let candidate = new Date(desired);
        for (let attempt = 0; attempt < 3; attempt += 1) {
            const difference = desired - new Date(localInput(candidate) + 'Z').valueOf();
            if (!difference) return candidate;
            candidate = new Date(candidate.valueOf() + difference);
        }
        return null;
    }

    function displayDate(value) {
        const date = utcDate(value);
        if (!date) return '–';
        const local = localInput(date);
        return new Date(local + 'Z').toLocaleString(undefined, {
            timeZone: 'UTC', year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
        });
    }

    function readPreference(key, fallback) {
        try {
            return window.localStorage.getItem('cgms-' + key) || fallback;
        } catch (error) {
            return fallback;
        }
    }

    function savePreference(key, value) {
        try {
            window.localStorage.setItem('cgms-' + key, value);
        } catch (error) {
            // The panel can still be used when browser storage is disabled.
        }
    }

    function useSettings() {
        const query = useRequest('/settings');
        const [value, setValue] = useState(null);
        const [saving, setSaving] = useState(false);
        const [message, setMessage] = useState(null);
        useEffect(() => {
            if (query.data) setValue(query.data);
        }, [query.data]);
        async function save(fields) {
            setSaving(true);
            setMessage(null);
            try {
                const updated = await request('/settings', 'PUT', fields);
                setValue((old) => ({ ...old, ...fields, ...updated }));
                setMessage({ type: 'success', text: t('Changes saved.') });
                return true;
            } catch (error) {
                setMessage({ type: 'error', text: errorMessage(error) });
                return false;
            } finally {
                setSaving(false);
            }
        }
        return { query, value, setValue, save, saving, message };
    }

    function SettingsContent({ model, children }) {
        return h(LoadState, { query: model.query }, () => model.value && h(Fragment, null,
            model.message && h(Notice, { type: model.message.type }, model.message.text),
            children(model.value)));
    }

    function App() {
        const available = pages.filter((page) => !page.cap || caps[page.cap]);
        function currentPage() {
            const requested = window.location.hash.slice(1);
            return available.some((page) => page.id === requested) ? requested : 'overview';
        }
        const [active, setActive] = useState(currentPage);
        const [theme, setTheme] = useState(() => readPreference('theme', 'light'));
        const [collapsed, setCollapsed] = useState(() => readPreference('collapsed', 'no') === 'yes');
        const title = available.find((page) => page.id === active).title;
        useEffect(() => {
            const onHashChange = () => setActive(currentPage());
            window.addEventListener('hashchange', onHashChange);
            return () => window.removeEventListener('hashchange', onHashChange);
        }, []);
        function navigate(id) {
            window.location.hash = id;
            setActive(id);
        }
        function updateTheme() {
            const next = theme === 'light' ? 'dark' : 'light';
            savePreference('theme', next);
            setTheme(next);
        }
        function toggleSidebar() {
            savePreference('collapsed', collapsed ? 'no' : 'yes');
            setCollapsed(!collapsed);
        }
        const screens = { overview: Overview, calendar: Calendar, queue: Queue, upcoming: Upcoming, accounts: Accounts,
            rules: Rules, templates: Templates, ai: AI, logs: Logs, diagnostics: Diagnostics, settings: Settings };
        return h('div', { className: 'cgms-app', 'data-theme': theme, 'data-collapsed': collapsed },
            h('aside', { className: 'cgms-sidebar' },
                h('div', { className: 'cgms-brand' },
                    h('span', { className: 'cgms-logo' }, h(Icon, { name: 'share-alt2' })),
                    h('div', { className: 'cgms-brand-text' }, h('strong', null, 'CGM'), h('span', null, t('Social Publisher')))),
                h('nav', { className: 'cgms-nav', 'aria-label': t('Social Publisher navigation') },
                    ['Publishing', 'Configuration', 'Administration'].map((group) => {
                        const links = available.filter((page) => page.group === group);
                        if (!links.length) return null;
                        return h('div', { className: 'cgms-nav-group', key: group },
                            h('span', { className: 'cgms-nav-label' }, t(group)),
                            links.map((page) => h('a', {
                                key: page.id, href: '#' + page.id, title: t(page.title), 'aria-current': active === page.id ? 'page' : undefined,
                            }, h(Icon, { name: page.icon }), h('span', { className: 'cgms-nav-text' }, t(page.title)))));
                    })),
                h('div', { className: 'cgms-sidebar-foot' },
                    h(Button, { icon: collapsed ? 'arrow-right-alt2' : 'arrow-left-alt2', onClick: toggleSidebar,
                        'aria-label': t(collapsed ? 'Expand sidebar' : 'Collapse sidebar'), 'aria-expanded': !collapsed },
                        h('span', { className: 'cgms-nav-text' }, t('Collapse sidebar'))))),
            h('main', { className: 'cgms-main', id: 'cgms-main' },
                h('header', { className: 'cgms-topbar' },
                    h('div', null, h('p', { className: 'cgms-breadcrumb' }, t('Social Publisher')), h('h1', null, t(title))),
                    h(Button, { icon: theme === 'light' ? 'admin-appearance' : 'lightbulb', onClick: updateTheme,
                        'aria-pressed': theme === 'dark' }, t(theme === 'light' ? 'Dark mode' : 'Light mode'))),
                h('div', { className: 'cgms-content' }, h(screens[active], { navigate, theme, key: active }))));
    }

const RecallControls = window.CGMSPShared?.RecallControls || (() => null);
function RecallDesk(){
    const [article,select]=useState('');
    const [current,open]=useState(0);
    const query=useRequest('/overview');
    if(!caps.recall)return null;
    return h(Panel,{title:'Emergency social recall',description:'Review outstanding incidents or enter an article ID to recall its social posts.'},
        ...(query.data?.recalls||[]).map(a=>h(Button,{key:a.post_id,onClick:()=>open(a.post_id)},a.title+' · '+a.state)),
        h('div',{className:'cgms-actions'},h(Text,{label:'Article ID',type:'number',min:1,value:article,onChange:select}),
        h(Button,{disabled:!(Number(article)>0),onClick:()=>open(Number(article))},'Review posts')),
        current>0&&h(RecallControls,{key:current,id:current,onUpdate:query.reload}));
}
function RecallPolicy(){
    const model=useSettings();
    return h(SettingsContent,{model},value=>h(Panel,{title:'Emergency social recall',description:'Unpublishing freezes pending distribution. Automatic deletion applies only to tracked posts. Manual recall can include older posts.'},
        h(Select,{label:'On unpublishing or password protection',value:value.recall_policy,options:[['window','Automatic within a time window'],['automatic','Automatic at any age'],['confirm','Ask for confirmation'],['disabled','Cancel pending only']],onChange:x=>putSetting(model,'recall_policy',x)}),
        value.recall_policy==='window'&&h(NumberField,{label:'Hours after social publication',min:1,max:8760,value:value.recall_hours,onChange:x=>putSetting(model,'recall_hours',x)}),
        h(SaveButton,{model,fields:{recall_policy:value.recall_policy,recall_hours:value.recall_hours}})));
}

    function Overview({ navigate }) {
        const query = useRequest('/overview');
        return h(LoadState, { query }, (data) => {
            const counts = data.counts || {};
            const metrics = [
                { label: 'Scheduled', icon: 'calendar-alt', value: counts.scheduled, link: 'calendar' },
                { label: 'Needs attention', icon: 'flag', value: Number(counts.failed || 0) + Number(counts.conflicts || 0), link: 'queue' },
                { label: 'Published', icon: 'yes-alt', value: (data.states || {}).published, link: 'queue' },
                { label: 'Drafts', icon: 'edit-page', value: counts.drafts, link: 'queue' },
            ];
            return h(Fragment, null,
                h('section', { className: 'cgms-hero' },
                    h('div', null, h('div', { className: 'cgms-eyebrow' }, t('Publishing workspace')),
                        h('h2', null, t('Plan and monitor social releases')),
                        h('p', null, t('Review social updates, manage destinations, and follow the status of each release.'))),
                    h('div', { className: 'cgms-hero-actions' }, h(Badge, { status: data.enabled ? 'enabled' : 'paused' }),
                        h(Button, { primary: true, icon: 'calendar-alt', onClick: () => navigate('calendar') }, t('Open calendar')))),
                h(RecallDesk),
                data.queue_error && h(Notice, { type: 'warning' }, data.queue_error),
                caps.accounts && config.credentials?.source==='none' && h(Panel,{title:t('Connect Ocoya'),description:t('Add your API key to discover brands and social accounts.'),tools:h(Button,{primary:true,onClick:()=>navigate('accounts')},t('Add API key'))}),
                h('div', { className: 'cgms-metrics' }, metrics.map((metric) => h('button', {
                    type: 'button', className: 'cgms-metric', key: metric.label, onClick: () => navigate(metric.link),
                }, h(Icon, { name: metric.icon }), h('strong', null, Number(metric.value || 0).toLocaleString()), h('span', null, t(metric.label))))),
                h('div', { className: 'cgms-grid cgms-grid-two' },
                    h(Panel, { title: t('Recent deliveries'), tools: h(Button, { onClick: () => navigate('queue') }, t('Open queue')) },
                        list(data.recent).length ? h('ul', { className: 'cgms-activity' }, list(data.recent).slice(0, 5).map((row, index) =>
                            h('li', { key: index }, h('span', null, row.post_title || t('WordPress post') + ' #' + row.post_id,
                                h('small', null, formatPlatforms(row))), h(Badge, { status: row.state }))))
                            : h(Empty, { title: t('No deliveries yet'), icon: 'list-view' })),
                    h(Panel, { title: t('Upcoming releases'), tools: h(Button, { onClick: () => navigate('upcoming') }, t('Review releases')) },
                        list(data.upcoming).length ? h('ul', { className: 'cgms-activity' }, list(data.upcoming).slice(0, 5).map((row) =>
                            h('li', { key: row.id }, h('span', null, row.title), h('small', null, displayDate(row.date_gmt)))))
                            : h(Empty, { title: t('No scheduled WordPress posts'), icon: 'clock' }))));
        });
    }

    function usePaged(path, initial = {}) {
        const [filters, setFilters] = useState({ search: '', ...initial });
        const [search, setSearch] = useState(filters.search);
        const [page, setPage] = useState(1);
        const update = (field, value) => {
            setPage(1);
            setFilters((old) => ({ ...old, [field]: value }));
        };
        useEffect(() => {
            const handle = window.setTimeout(() => update('search', search.trim()), 250);
            return () => window.clearTimeout(handle);
        }, [search]);
        const query = useRequest(withQuery(path, { ...filters, page, per_page: filters.per_page || 25 }));
        return { query, filters, update, search, setSearch, page, setPage };
    }

    function Dialog({ title, onClose, children, wide }) {
        if (!Modal) return null;
        return h(Modal, { title, onRequestClose: onClose, className: 'cgms-dialog' + (wide ? ' cgms-dialog-wide' : ''),
            shouldCloseOnClickOutside: false }, children);
    }

    function Confirm({ title, message, onClose, onConfirm }) {
        return h(Dialog, { title, onClose }, h('p', null, message),
            h('div', { className: 'cgms-actions cgms-actions-end' }, h(Button, { onClick: onClose }, t('Go back')),
                h(Button, { primary: true, onClick: onConfirm }, title)));
    }

    function stateActions(state) {
        const status = String(state || '');
        const actions = [];
        if (caps.approve && ['draft', 'pending', 'manual', 'awaiting_approval'].includes(status)) actions.push('approve');
        if (caps.schedule && ['failed', 'unknown'].includes(status)) actions.push('retry');
        if (caps.schedule) actions.push('sync');
        if (caps.cancel && ['draft', 'scheduled', 'pending', 'failed', 'awaiting_approval'].includes(status)) actions.push('cancel');
        if (caps.schedule && status === 'conflict') actions.push('resolve_wp', 'resolve_remote');
        return actions;
    }

    function ActionMenu({ actions, onAction, disabled, label }) {
        return h('select', { className: 'cgms-action-select', value: '', disabled, 'aria-label': label,
            onChange: (event) => { if (event.target.value) onAction(event.target.value); } },
            h('option', { value: '' }, t('Actions')),
            actions.map((action) => h('option', { value: action, key: action }, t(actionTitles[action]))));
    }

    function RemoteState({ row }) {
        return h('div', { className: 'cgms-stack-small' }, h(Badge, { status: row.state }),
            row.remote_id && h('small', { title: row.remote_id }, row.remote_id));
    }

    function Queue() {
        const model = usePaged('/deliveries', { status: '', platform: '', account_id: '', mode: '' });
        const accountQuery = useRequest('/accounts');
        const [selected, setSelected] = useState([]);
        const [detail, setDetail] = useState(null);
        const [confirm, setConfirm] = useState(null);
        const [busy, setBusy] = useState(false);
        const [message, setMessage] = useState(null);
        useEffect(() => setSelected([]), [model.filters, model.page]);
        const accounts = flattenAccounts(accountQuery.data);
        const platformOptions = Array.from(new Set(accounts.map((account) => account.platform).filter(Boolean)));
        const bulkActions = [
            ...(caps.approve ? ['approve'] : []), ...(caps.schedule ? ['sync', 'retry'] : []), ...(caps.cancel ? ['cancel'] : []),
        ];
        async function act(action, ids) {
            setBusy(true);
            setConfirm(null);
            setMessage(null);
            try {
                const result = await (ids.length === 1 ? request('/posts/' + ids[0] + '/actions', 'POST', { action })
                    : request('/bulk', 'POST', { action, ids }));
                const failures = items(result).filter((entry) => entry.ok === false);
                setMessage(failures.length ? { type: 'warning', text: failures.map((failure) => failure.error || t('Action failed.')).join(' ') }
                    : { type: 'success', text: t('Action accepted. Refresh to check delivery status.') });
                setSelected([]);
                model.query.reload();
            } catch (error) {
                setMessage({ type: 'error', text: errorMessage(error) });
            } finally {
                setBusy(false);
            }
        }
        function choose(action, ids) {
            if (confirmCopy[action]) setConfirm({ action, ids });
            else act(action, ids);
        }
        return h(Fragment, null,
            h(Panel, { title: t('Deliveries'), description: t('Actions apply to the WordPress post and its matching social destinations.'),
                tools: h(Button, { icon: 'update', onClick: model.query.reload }, t('Refresh')) },
                h('div', { className: 'cgms-filters' },
                    h(Text, { label: t('Search'), type: 'search', value: model.search, onChange: model.setSearch, placeholder: t('Title, ID, or account') }),
                    h(Select, { label: t('Status'), value: model.filters.status, options: [['', 'All statuses'], ...stateOptions], onChange: (value) => model.update('status', value) }),
                    h(Select, { label: t('Platform'), value: model.filters.platform,
                        options: [['', 'All platforms'], ...platformOptions.map((platform) => [platform, phrase(platform)])], onChange: (value) => model.update('platform', value) }),
                    h(Select, { label: t('Account'), value: model.filters.account_id, options: [['', 'All accounts'], ...accounts.map((account) => [account.id, account.name])],
                        onChange: (value) => model.update('account_id', value) }),
                    h(Select, { label: t('Mode'), value: model.filters.mode, options: [['', 'All modes'], ...modeOptions], onChange: (value) => model.update('mode', value) })),
                message && h(Notice, { type: message.type }, message.text),
                h(LoadState, { query: model.query }, (data) => {
                    const rows = items(data);
                    if (!rows.length) return h(Empty, { title: t('No deliveries found'), description: t('Social deliveries appear when a post enters the publishing workflow.'),
                        icon: 'list-view' });
                    const ids = Array.from(new Set(rows.filter((row) => row.edit_url).map((row) => Number(row.post_id))));
                    const allSelected = ids.length > 0 && ids.every((id) => selected.includes(id));
                    return h(Fragment, null,
                        bulkActions.length > 0 && h('div', { className: 'cgms-actions cgms-bulk' },
                            h(ActionMenu, { actions: bulkActions, label: t('Bulk actions for selected posts'), disabled: busy || !selected.length,
                                onAction: (action) => choose(action, selected) }),
                            h('span', { role: 'status' }, selected.length + ' ' + t('posts selected'))),
                        h(DataTable, { label: t('Social deliveries'), rows,
                            rowKey: (row) => row.post_id + ':' + row.account_id,
                            columns: [
                                h(Check, { 'aria-label': t('Select all editable posts on this page'), checked: allSelected,
                                    disabled: !ids.length || busy, onChange: (value) => setSelected(value ? ids : []) }),
                                t('WordPress post'), t('Destination'), t('Status'), t('Social release'), t('Attempts'), t('Actions'),
                            ],
                            render: (row) => {
                                const id = Number(row.post_id);
                                const editable = !!row.edit_url;
                                const title = row.post_title || t('Post') + ' #' + id;
                                const account = accounts.find((match) => String(match.id) === String(row.account_id));
                                const actions = editable ? stateActions(row.state) : [];
                                return [
                                    h(Check, { 'aria-label': t('Select') + ' ' + title, checked: selected.includes(id), disabled: !editable || busy,
                                        onChange: (value) => setSelected((old) => value ? [...old, id] : old.filter((stored) => stored !== id)) }),
                                    h('div', { className: 'cgms-stack-small' }, editable ? h('button', { type: 'button', className: 'cgms-text-button', onClick: () => setDetail(id) }, title) : title,
                                        row.error && h('small', { className: 'cgms-error-text' }, row.error)),
                                    h('div', { className: 'cgms-stack-small' },
                                        h('strong', null, list(row.channel_ids).length > 1 ? list(row.channel_ids).length + ' ' + t('channels (1 Ocoya post)') : (account ? account.name : row.account_id)),
                                        h('small', null, formatPlatforms(row))),
                                    h(RemoteState, { row }), displayDate(row.release_gmt), Number(row.attempts || 0),
                                    actions.length > 0 && h(ActionMenu, { actions, disabled: busy, label: t('Actions for') + ' ' + title,
                                        onAction: (action) => choose(action, [id]) }),
                                ];
                            } }),
                        h(Paginate, { data, page: model.page, onPage: model.setPage }));
                })),
            detail && h(PostDialog, { id: detail, onClose: () => setDetail(null), onUpdate: model.query.reload }),
            confirm && h(Confirm, { title: t(actionTitles[confirm.action]), message: t(confirmCopy[confirm.action]),
                onClose: () => setConfirm(null), onConfirm: () => act(confirm.action, confirm.ids) }));
    }

    function civilDate(key) {
        return new Date(key + 'T12:00:00Z');
    }

    function civilKey(date) {
        return date.toISOString().slice(0, 10);
    }

    function shiftDay(date, count) {
        const result = new Date(date);
        result.setUTCDate(result.getUTCDate() + count);
        return result;
    }

    function formattedCivil(date, options) {
        return date.toLocaleDateString(undefined, { ...options, timeZone: 'UTC' });
    }

    async function calendarFetch(path, start, end, signal) {
        let page = 1;
        let records = [];
        let data;
        do {
            data = await request(withQuery(path, {
                from: civilKey(shiftDay(start, -1)), to: civilKey(shiftDay(end, 1)), page, per_page: 100,
            }), 'GET', undefined, signal);
            records = records.concat(items(data));
            page += 1;
        } while (page <= Number(data.total_pages || 1));
        return records;
    }

    function Calendar() {
        const views = [['month', 'Month'], ['week', 'Week'], ['day', 'Day'], ['agenda', 'Agenda'], ['list', 'List']];
        const [view, setView] = useState('month');
        const [date, setDate] = useState(() => civilDate(localInput(new Date()).slice(0, 10)));
        const [filter, setFilter] = useState('');
        const [detail, setDetail] = useState(null);
        const [revision, setRevision] = useState(0);
        const [query, setQuery] = useState({ loading: true, error: '', data: null });
        const today = localInput(new Date()).slice(0, 10);
        const first = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1, 12));
        const priorWeekDay = (date.getUTCDay() + 6) % 7;
        const monthShift = (first.getUTCDay() + 6) % 7;
        const start = view === 'month' ? shiftDay(first, -monthShift) : view === 'week' ? shiftDay(date, -priorWeekDay) : date;
        const dayCount = view === 'month' ? 42 : view === 'week' ? 7 : view === 'day' ? 1 : 30;
        const end = shiftDay(start, dayCount - 1);
        useEffect(() => {
            const controller = new AbortController();
            let active = true;
            setQuery({ loading: true, error: '', data: null });
            Promise.all(['/deliveries', '/upcoming'].map((path) => calendarFetch(path, start, end, controller.signal))).then(([deliveries, upcoming]) => {
                if (!active) return;
                const rows = deliveries.map((row) => ({ id: Number(row.post_id), date: row.release_gmt, title: row.post_title || t('Post') + ' #' + row.post_id,
                    editable: !!row.edit_url, state: row.state, kind: 'social', destination: formatPlatforms(row) || row.account_id, key: row.post_id + ':' + row.account_id }));
                rows.push(...upcoming.map((row) => ({ id: row.id, date: row.date_gmt, title: row.title, editable: !!row.edit_url,
                    state: 'wordpress', kind: 'wordpress', destination: 'WordPress', key: 'wp:' + row.id })));
                const data = rows.filter((row) => utcDate(row.date)).map((row) => ({ ...row, local: localInput(utcDate(row.date)) }))
                    .filter((row) => row.local.slice(0, 10) >= civilKey(start) && row.local.slice(0, 10) <= civilKey(end))
                    .sort((left, right) => left.local.localeCompare(right.local));
                setQuery({ loading: false, error: '', data });
            }).catch((error) => {
                if (active) setQuery({ loading: false, error: errorMessage(error), data: null });
            });
            return () => { active = false; controller.abort(); };
        }, [civilKey(start), civilKey(end), revision]);
        const reload = () => setRevision((old) => old + 1);
        function move(direction) {
            if (view === 'month') setDate(new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + direction, 1, 12)));
            else setDate(shiftDay(date, dayCount * direction));
        }
        const label = view === 'month'
            ? formattedCivil(date, { month: 'long', year: 'numeric' })
            : formattedCivil(start, { month: 'short', day: 'numeric', year: 'numeric' })
                + (dayCount > 1 ? ' – ' + formattedCivil(end, { month: 'short', day: 'numeric', year: 'numeric' }) : '');
        const headings = Array.from({ length: 7 }, (_, index) => formattedCivil(shiftDay(civilDate('2024-01-01'), index), { weekday: 'short' }));
        const eventsFor = (rows, key) => rows.filter((entry) => entry.local.slice(0, 10) === key);
        function event(row) {
            const content = h(Fragment, null, h('span', null, row.title), h('small', null, row.local.slice(11) + ' · ' + row.destination));
            return row.editable ? h('button', { key: row.key, type: 'button', className: 'cgms-event', onClick: () => setDetail(row.id), 'data-status': row.state }, content)
                : h('div', { key: row.key, className: 'cgms-event', 'data-status': row.state }, content);
        }
        return h(Fragment, null,
            h(Notice, { type: 'warning' }, t('WordPress and social release times are independent. Changing a social release does not change the WordPress publication date.')),
            h(Panel, { title: label, description: t('Time zone') + ' · ' + zone,
                tools: h('div', { className: 'cgms-actions' },
                    h(Button, { icon: 'arrow-left-alt2', onClick: () => move(-1), 'aria-label': t('Previous period') }),
                    h(Button, { onClick: () => setDate(civilDate(today)) }, t('Today')),
                    h(Button, { icon: 'arrow-right-alt2', onClick: () => move(1), 'aria-label': t('Next period') })) },
                h('div', { className: 'cgms-calendar-options' },
                    h('div', { className: 'cgms-segments', role: 'group', 'aria-label': t('Calendar view') }, views.map(([key, title]) =>
                        h(Button, { key, 'aria-pressed': key === view, onClick: () => setView(key) }, t(title)))),
                    h(Select, { label: t('Show'), value: filter, options: [['', 'All releases'], ['social', 'Social releases'], ['wordpress', 'WordPress releases']],
                        onChange: setFilter })),
                h(LoadState, { query: { ...query, reload } }, (data) => {
                    const rows = filter ? data.filter((row) => row.kind === filter) : data;
                    if (view === 'month' || view === 'week') return h('div', { className: 'cgms-calendar-scroll', tabIndex: 0, 'aria-label': t('Calendar grid') },
                        h('div', { className: 'cgms-calendar-grid' },
                            headings.map((heading) => h('div', { key: heading, className: 'cgms-calendar-weekday' }, heading)),
                            Array.from({ length: dayCount }, (_, index) => {
                                const day = shiftDay(start, index);
                                const key = civilKey(day);
                                const events = eventsFor(rows, key);
                                const outside = view === 'month' && first.getUTCMonth() !== day.getUTCMonth();
                                return h('div', { key, className: 'cgms-calendar-cell', 'data-outside': outside || undefined, 'data-today': today === key || undefined },
                                    h('button', { type: 'button', className: 'cgms-calendar-day', onClick: () => { setView('day'); setDate(day); },
                                        'aria-label': formattedCivil(day, { month: 'long', day: 'numeric', year: 'numeric' }) }, day.getUTCDate()),
                                    events.slice(0, 3).map(event),
                                    events.length > 3 && h('button', { type: 'button', className: 'cgms-text-button',
                                        onClick: () => { setView('day'); setDate(day); } }, '+' + (events.length - 3) + ' ' + t('more')));
                            })));
                    if (!rows.length) return h(Empty, { title: t('No releases in this period'), icon: 'calendar-alt' });
                    if (view === 'list') return h(DataTable, { label: t('Calendar releases'), columns: [t('Date'), t('Post'), t('Destination'), t('Status')],
                        rows, rowKey: (row) => row.key, render: (row) => [displayDate(row.date), event(row), row.destination, h(Badge, { status: row.state })] });
                    const dates = Array.from(new Set(rows.map((row) => row.local.slice(0, 10))));
                    return h('div', { className: 'cgms-agenda' }, dates.map((key) => h('section', { key },
                        h('h3', null, formattedCivil(civilDate(key), { weekday: 'long', month: 'long', day: 'numeric' })), eventsFor(rows, key).map(event))));
                })),
            detail && h(PostDialog, { id: detail, onClose: () => setDetail(null), onUpdate: reload }));
    }

    function flattenAccounts(data) {
        return items(data).flatMap((brand) => list(brand.channels).map((account) => ({
            ...account, id: String(account.id), brand_id: String(brand.id), brand_name: brand.name || String(brand.id),
        })));
    }

    function DateField({ label, value, onChange, disabled }) {
        const date = utcDate(value);
        const [text, setText] = useState(() => date ? localInput(date) : '');
        useEffect(() => setText(date ? localInput(date) : ''), [value]);
        const invalid = !!text && !localToUtc(text);
        return h(Text, { label, type: 'datetime-local', step: 60, value: text, disabled, 'aria-invalid': invalid || undefined,
            help: invalid ? t('This local time is unavailable. Choose another time.') : t('Time zone') + ' · ' + zone,
            onChange: (input) => {
                setText(input);
                const utc = localToUtc(input);
                if (utc || !input) onChange(utc ? utc.toISOString() : '');
            } });
    }

    function Plan({ plan }) {
        if (!plan) return null;
        return h('div', { className: 'cgms-plan' },
            plan.error && h(Notice, { type: 'warning' }, plan.error),
            !list(plan.items).length && !plan.error && h(Empty, { title: t('No social destinations match this post'), icon: 'share-alt2' }),
            list(plan.items).map((row, index) => h('article', { className: 'cgms-preview-card', key: row.account_id || index },
                h('div', { className: 'cgms-preview-head' },
                    h('div', null, h('strong', null, formatPlatforms(row) || t('Ocoya post')),
                        h('small', null, list(row.account_ids).length > 1 ? list(row.account_ids).length + ' ' + t('channels · 1 Ocoya post') : row.account_id)),
                    row.mode && h(Badge, { status: row.mode })),
                row.text && h('p', { className: 'cgms-caption' }, row.text),
                row.media_url && /^https?:\/\//i.test(row.media_url) && h('a', { href: row.media_url, target: '_blank', rel: 'noopener noreferrer' }, t('View selected media')),
                h('dl', { className: 'cgms-facts' },
                    h('dt', null, t('Social release')), h('dd', null, displayDate(row.release_gmt)),
                    row.embargo_gmt && h(Fragment, null, h('dt', null, t('Embargo')), h('dd', null, displayDate(row.embargo_gmt))),
                    h('dt', null, t('Characters')), h('dd', null, Array.from(row.text || '').length + (row.character_limit ? ' / ' + row.character_limit : ''))),
                row.validation && h(Notice, { type: 'warning' }, row.validation))),
            list(plan.matches).length > 0 && h('div', null, h('h3', null, t('Matched rules')),
                h('ul', { className: 'cgms-list' }, list(plan.matches).map((match, index) =>
                    h('li', { key: index }, typeof match === 'string' ? match : (match.name || match.id) + (match.platform ? ' · ' + phrase(match.platform) : ''))))));
    }

    function PostDialog({ id, onClose, onUpdate }) {
        const query = useRequest('/posts/' + id);
        const accountQuery = useRequest('/accounts');
        const [overrides, setOverrides] = useState(null);
        const [preview, setPreview] = useState(null);
        const [message, setMessage] = useState(null);
        const [busy, setBusy] = useState(false);
        const [confirm, setConfirm] = useState(null);
        const [selectedPlatform, setSelectedPlatform] = useState('');
        const [scheduleDate, setScheduleDate] = useState('');
        useEffect(() => {
            if (query.data) {
                const stored = (query.data.state || {}).overrides || {};
                setOverrides(stored);
                setScheduleDate(stored.schedule_gmt || '');
            }
        }, [query.data]);
        const update = (field, value) => {
            setPreview(null);
            setOverrides((old) => ({ ...old, [field]: value }));
        };
        const updatePlatform = (field, value) => {
            setPreview(null);
            setOverrides((old) => ({
                ...old, platforms: { ...old.platforms, [selectedPlatform]: { ...(old.platforms || {})[selectedPlatform], [field]: value } },
            }));
        };
        async function run(type, action) {
            setConfirm(null);
            setBusy(true);
            setMessage(null);
            try {
                if (type === 'preview') {
                    const response = await request('/posts/' + id + '/preview', 'POST', { overrides });
                    setPreview(response.plan || response);
                    setMessage({ type: 'success', text: t('Preview updated.') });
                } else {
                    if (type === 'save') await request('/posts/' + id, 'PUT', { overrides, revision: Number(query.data.state?.revision || 0) });
                    else await request('/posts/' + id + '/actions', 'POST', { action, revision: Number(query.data.state?.revision || 0), schedule_gmt: action === 'schedule' ? scheduleDate : undefined });
                    setMessage({ type: 'success', text: t(type === 'save' ? 'Post settings saved.' : 'Action accepted.') });
                    setPreview(null);
                    query.reload();
                    if (onUpdate) onUpdate();
                }
            } catch (error) {
                setMessage({ type: 'error', text: errorMessage(error) });
            } finally {
                setBusy(false);
            }
        }
        const canConfirm = confirm && confirmCopy[confirm];
        return h(Dialog, { title: t('Review social release'), onClose, wide: true },
            h(LoadState, { query }, (data) => {
                if (!overrides) return h(Loading);
                const post = data.post || {};
                const permissions = data.permissions || {};
                const deliveries = list(data.deliveries);
                const plan = preview || data.plan;
                const accounts = flattenAccounts(accountQuery.data);
                const platforms = Array.from(new Set([...accounts.map((account) => account.platform), ...Object.keys(overrides.platforms || {})].filter(Boolean)));
                const platform = (overrides.platforms || {})[selectedPlatform] || {};
                const schedule = permissions.schedule && caps.schedule;
                return h('div', { className: 'cgms-modal-content' },
                    h('div', { className: 'cgms-post-summary' },
                        h('div', null, h('h3', null, post.title || ('#' + id)),
                            h('p', null, (postTypes[post.post_type] || phrase(post.post_type)) + ' · ' + t('WordPress publication') + ' · ' + displayDate(post.date_gmt))),
                        post.edit_url && h('a', { className: 'cgms-anchor-button', href: post.edit_url }, t('Edit in WordPress'))),
                    h(Notice, { type: 'warning' }, t('Social release timing is independent of the WordPress publication date.')),
                    message && h(Notice, { type: message.type }, message.text),
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        h('section', { className: 'cgms-section' }, h('h3', null, t('Post overrides')),
                            h(Check, { label: t('Share this article to socials'),
                                help: t('Nothing is sent to Ocoya unless this is explicitly enabled.'),
                                checked: overrides.enabled === true, disabled: !permissions.edit,
                                onChange: (value) => update('enabled', value) }),
                            h(Select, { label: t('Mode'), value: overrides.mode, disabled: !permissions.edit,
                                options: [['', 'Inherit mode'], ...modeOptions], onChange: (value) => update('mode', value) }),
                            h(NumberField, { label: t('Delay in minutes'), value: overrides.delay, disabled: !permissions.edit, onChange: (value) => update('delay', value) }),
                            h(DateField, { label: t('Embargo'), value: overrides.embargo_gmt, disabled: !permissions.edit || !schedule,
                                onChange: (value) => update('embargo_gmt', value) }),
                            !!accounts.length && h('fieldset', { className: 'cgms-fieldset' }, h('legend', null, t('Destination overrides')),
                                h('small', null, t('Clear all selections to use destinations from publishing rules.')),
                                accounts.map((account) => h(Check, { key: account.id, label: account.name + ' · ' + account.brand_name,
                                    checked: list(overrides.account_ids).map(String).includes(account.id), disabled: !permissions.edit,
                                    onChange: (checked) => update('account_ids', checked ? [...list(overrides.account_ids), account.id]
                                        : list(overrides.account_ids).filter((stored) => String(stored) !== account.id)) }))),
                            platforms.length > 0 && h(Select, { label: t('Platform customization'), value: selectedPlatform,
                                options: [['', 'Choose a platform'], ...platforms.map((name) => [name, phrase(name)])], onChange: setSelectedPlatform }),
                            selectedPlatform && h(Fragment, null,
                                h(Text, { label: t('Caption override'), multiline: true, disabled: !permissions.edit, value: platform.text,
                                    onChange: (value) => updatePlatform('text', value) }),
                                h(NumberField, { label: t('Media attachment ID'), disabled: !permissions.edit, value: platform.media_id,
                                    onChange: (value) => updatePlatform('media_id', value) }),
                                h(NumberField, { label: t('Platform delay in minutes'), disabled: !permissions.edit, value: platform.delay,
                                    onChange: (value) => updatePlatform('delay', value) })),
                            h('div', { className: 'cgms-actions' },
                                h(Button, { onClick: () => run('preview'), disabled: busy, icon: 'visibility' }, t('Refresh preview')),
                                permissions.edit && h(Button, { primary: true, onClick: () => run('save'), disabled: busy }, t('Save overrides')))),
                        h('section', { className: 'cgms-section' }, h('h3', null, t('Destination preview')), h(Plan, { plan }))),
                    h('section', { className: 'cgms-section' }, h('h3', null, t('Publishing actions')),
                        schedule && h('div', { className: 'cgms-actions cgms-schedule-row' }, h(DateField, { label: t('Social release time'), value: scheduleDate, onChange: setScheduleDate }),
                            h(Button, { primary: true, icon: 'calendar-alt', disabled: busy || !scheduleDate, onClick: () => run('action', 'schedule') }, t('Schedule social release'))),
                        h('div', { className: 'cgms-actions' },
                            permissions.approve && h(Button, { disabled: busy, onClick: () => run('action', 'approve') }, t('Approve')),
                            permissions.cancel && h(Button, { disabled: busy, onClick: () => setConfirm('cancel') }, t('Cancel publishing')),
                            schedule && h(Button, { disabled: busy, onClick: () => run('action', 'sync') }, t('Sync status')),
                            schedule && deliveries.some((row) => ['failed', 'unknown'].includes(row.state)) &&
                                h(Button, { disabled: busy, onClick: () => run('action', 'retry') }, t('Retry delivery')),
                            schedule && permissions.approve && h(Button, { disabled: busy, onClick: () => setConfirm('redistribute') }, t('Redistribute'))),
                        canConfirm && h(Notice, { type: 'warning' }, t(confirmCopy[confirm]),
                            h('div', { className: 'cgms-actions' }, h(Button, { onClick: () => setConfirm(null) }, t('Go back')),
                                h(Button, { primary: true, onClick: () => run('action', confirm) }, t(actionTitles[confirm]))))),
                    deliveries.length > 0 && h('section', { className: 'cgms-section' }, h('h3', null, t('Current deliveries')),
                        deliveries.map((row) => h('article', { className: 'cgms-preview-card', key: row.account_id },
                            h('div', { className: 'cgms-preview-head' },
                                h('div', null,
                                    h('strong', null, formatPlatforms(row) || t('Social account')),
                                    h('small', null, list(row.channel_ids).length > 1 ? list(row.channel_ids).length + ' ' + t('channels') : row.account_id)),
                                h(RemoteState, { row })),
                            row.error && h(Notice, { type: row.state === 'failed' ? 'error' : 'warning' }, row.error),
                            row.state === 'conflict' && h(Fragment, null,
                                h('div', { className: 'cgms-grid cgms-grid-two' },
                                    h('div', null, h('h4', null, t('WordPress version')), h('p', { className: 'cgms-caption' }, row.caption || '–'),
                                        h('small', null, displayDate(row.release_gmt))),
                                    h('div', null, h('h4', null, t('Remote version')), h('p', { className: 'cgms-caption' }, row.remote_caption || '–'),
                                        h('small', null, displayDate(row.remote_gmt)))),
                                schedule && h('div', { className: 'cgms-actions' },
                                    h(Button, { onClick: () => setConfirm('resolve_wp') }, t(actionTitles.resolve_wp)),
                                    h(Button, { onClick: () => setConfirm('resolve_remote') }, t(actionTitles.resolve_remote))))))));
            }));
    }

    function Upcoming() {
        const model = usePaged('/upcoming', { status: 'future' });
        const [selected, setSelected] = useState([]);
        const [detail, setDetail] = useState(null);
        const [wizard, setWizard] = useState(null);
        useEffect(() => setSelected([]), [model.filters, model.page]);
        const canBackfill = caps.schedule && caps.approve;
        return h(Fragment, null,
            h(Notice, { type: 'warning' }, t('WordPress and social schedules are independent. Enrolling a post adds it to social publishing without changing its WordPress schedule.')),
            h(Panel, { title: t('WordPress releases'), description: t('Review scheduled posts and select items to enroll in social publishing.'),
                tools: canBackfill && h(Button, { primary: true, disabled: !selected.length, icon: 'plus-alt2', onClick: () => setWizard(selected) },
                    t('Review enrollment') + (selected.length ? ' (' + selected.length + ')' : '')) },
                h('div', { className: 'cgms-filters' },
                    h(Text, { label: t('Search'), type: 'search', value: model.search, onChange: model.setSearch, placeholder: t('Post title or ID') }),
                    h(Select, { label: t('WordPress status'), value: model.filters.status,
                        options: [['future', 'Scheduled'], ['publish', 'Published']], onChange: (value) => model.update('status', value) })),
                h(LoadState, { query: model.query }, (data) => {
                    const rows = items(data);
                    if (!rows.length) return h(Empty, { title: t('No WordPress releases found'), icon: 'clock' });
                    const ids = rows.filter((row) => row.edit_url).map((row) => Number(row.id));
                    return h(Fragment, null,
                        h(DataTable, { label: t('WordPress releases'), rows, columns: [
                            canBackfill ? h(Check, { 'aria-label': t('Select all editable posts on this page'), checked: ids.length > 0 && ids.every((id) => selected.includes(id)),
                                disabled: !ids.length, onChange: (value) => setSelected(value ? ids : []) }) : t('ID'),
                            t('Post'), t('Type'), t('WordPress publication'), t('Social workflow'),
                        ], render: (row) => [
                            canBackfill ? h(Check, { 'aria-label': t('Select') + ' ' + row.title, checked: selected.includes(Number(row.id)), disabled: !row.edit_url,
                                onChange: (value) => setSelected((old) => value ? [...old, Number(row.id)] : old.filter((id) => id !== Number(row.id))) }) : row.id,
                            row.edit_url ? h('button', { type: 'button', className: 'cgms-text-button', onClick: () => setDetail(Number(row.id)) }, row.title) : row.title,
                            postTypes[row.post_type] || phrase(row.post_type), displayDate(row.date_gmt),
                            h(Badge, { status: (row.state || {}).eligible && Number((row.state || {}).eligible) ? 'enrolled' : 'not enrolled' }),
                        ] }),
                        h(Paginate, { data, page: model.page, onPage: model.setPage }));
                })),
            detail && h(PostDialog, { id: detail, onClose: () => setDetail(null), onUpdate: model.query.reload }),
            wizard && h(Backfill, { ids: wizard, onClose: () => setWizard(null), onDone: () => { setSelected([]); model.query.reload(); } }));
    }

    function Backfill({ ids, onClose, onDone }) {
        const [stage, setStage] = useState('preview');
        const [result, setResult] = useState(null);
        const [busy, setBusy] = useState(false);
        const [error, setError] = useState('');
        async function enroll(dryRun, selected) {
            setBusy(true);
            setError('');
            try {
                const response = await request('/backfill', 'POST', { ids: selected, dry_run: dryRun });
                setResult(response);
                setStage(dryRun ? 'review' : 'complete');
                if (!dryRun) onDone();
            } catch (failure) {
                setError(errorMessage(failure));
            } finally {
                setBusy(false);
            }
        }
        const rows = items(result);
        const permitted = rows.filter((row) => row.ok).map((row) => row.id);
        return h(Dialog, { title: t('Enroll upcoming releases'), onClose, wide: true },
            h('ol', { className: 'cgms-steps', 'aria-label': t('Enrollment progress') },
                [['preview', 'Preview'], ['review', 'Review'], ['complete', 'Result']].map(([key, title]) =>
                    h('li', { key, 'aria-current': key === stage ? 'step' : undefined }, t(title)))),
            error && h(Notice, { type: 'error' }, error),
            stage === 'preview' && h('p', null, ids.length + ' ' + t('posts selected. Preview the destinations and validation for each post before enrolling.')),
            stage === 'review' && h(Notice, null, t('Review the destinations below. Confirming enrolls the eligible posts in the social publishing workflow.')),
            rows.map((row) => h('details', { className: 'cgms-disclosure', key: row.id, open: row.ok ? undefined : true },
                h('summary', null, (row.post || {}).title || t('Post') + ' #' + row.id, ' ', h(Badge, { status: row.ok ? (stage === 'complete' ? 'enrolled' : 'ready') : 'failed' })),
                row.error && h(Notice, { type: 'error' }, row.error),
                row.plan && h(Plan, { plan: row.plan }))),
            h('div', { className: 'cgms-actions cgms-actions-end' },
                h(Button, { onClick: onClose }, t(stage === 'complete' ? 'Done' : 'Close')),
                stage === 'preview' && h(Button, { primary: true, disabled: busy, onClick: () => enroll(true, ids) }, t('Run preview')),
                stage === 'review' && h(Button, { primary: true, disabled: busy || !permitted.length, onClick: () => enroll(false, permitted) },
                    t('Confirm enrollment') + ' (' + permitted.length + ')')));
    }

    function words(value) {
        return String(value || '').split(/[,\n]/).map((word) => word.trim()).filter(Boolean);
    }

    function rowId(prefix) {
        return prefix + '-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
    }

    function removeAt(rows, position) {
        return rows.filter((row, index) => index !== position);
    }

    function replaceAt(rows, position, values) {
        return rows.map((row, index) => index === position ? { ...row, ...values } : row);
    }

    function SaveButton({ model, fields, disabled }) {
        return h(Button, { primary: true, disabled: model.saving || disabled, onClick: () => model.save(fields) },
            t(model.saving ? 'Saving…' : 'Save changes'));
    }

    function OcoyaKey({ status }) {
        const form = config.credentials || {};
        if (status.source === 'config') return h(Notice, null, t('The Ocoya key is managed in wp-config.php. Remove the non-empty CGM_SP_OCOYA_KEY setting to manage it here.'));
        if (!caps.credentials || !form.url) return h(Notice, null, t('An administrator can manage the Ocoya API key here.'));
        const saved = status.source === 'saved';
        const fields = () => h(Fragment, null,
            h('input', { type: 'hidden', name: 'action', value: 'cgm_sp_ocoya_key' }),
            h('input', { type: 'hidden', name: '_wpnonce', value: form.nonce }));
        const failed = ['unavailable','rejected','queue_failed'].includes(status.status);
        return h('div', { className: 'cgms-key' },
            status.pending && h(Notice, null, t('Checking your key in the background. Account discovery follows automatically. If this takes more than a minute, check Action Scheduler.')),
            failed && h(Notice, { type: 'error' }, (status.status === 'rejected' ? t('Ocoya rejected the new key.') : t('The connection check could not finish. Try again.')) + (saved ? t(' Your previous key is still active.') : '')),
            status.source === 'unreadable' && h(Notice, { type: 'error' }, t('The saved key cannot be decrypted. Enter it again after checking your WordPress salts.')),
            !status.supported && h(Notice, { type: 'error' }, t('Enable OpenSSL with AES-256-GCM or configure the key in wp-config.php.')),
            status.supported && h('form', { action: form.url, method: 'post', autoComplete: 'off', className: 'cgms-key-entry' },
                fields(), h('input', {type:'hidden', name:'intent', value:'save'}),
                h('label', {className:'cgms-field'}, h('span', null, t('Ocoya API key')),
                    h('input', {type:'password', name:'ocoya_key', required:true, maxLength:4096, autoComplete:'new-password', autoCapitalize:'none', spellCheck:false,
                        placeholder:saved ? t('Key saved. Paste a replacement here') : t('Paste your Ocoya API key')})),
                h(Button, {type:'submit', primary:true, icon:'admin-network'}, t('Save and test'))),
            h('div', {className:'cgms-key-foot'}, h('small', null, t('Encrypted on this site. A replacement takes effect only after verification.')),
                (saved || status.pending || status.source==='unreadable') && h('form', { action:form.url, method:'post', onSubmit:e=>{
                    if(!window.confirm(t('Remove saved and pending Ocoya keys? WordPress will lose access. Posts already scheduled in Ocoya may still publish.'))) e.preventDefault();
                }}, fields(),h('input',{type:'hidden',name:'intent',value:'remove'}), h(Button,{type:'submit'},t('Remove key')))));
    }


    function Accounts() {
        const model = useSettings();
        const roster = useRequest('/accounts?include_health=1');
        const diagnostics = useRequest(caps.diagnostics ? '/diagnostics' : null);
        const [routeFields, setRouteFields] = useState(null);
        const [presetFields, setPresetFields] = useState(null);
        const [discovering, setDiscovering] = useState(false);
        const [message, setMessage] = useState(null);
        const timer = useRef(null);
        const brands = items(roster.data);
        const health = roster.data?.connection || diagnostics.data?.connection || {};
        const keyStatus = roster.data?.credential || config.credentials || {};
        const configured = roster.data?.key_configured ?? diagnostics.data?.key_configured;
        useEffect(() => { if (!keyStatus.pending) return; let tries=0; const poll=window.setInterval(()=>{ refresh(); if (++tries>=30) window.clearInterval(poll); },3000); return ()=>window.clearInterval(poll); },[keyStatus.pending]);
        useEffect(() => () => window.clearTimeout(timer.current), []);
        useEffect(() => {
            if (model.value) {
                setRouteFields(list(model.value.routes).map((route) => ({
                    ...route, domains_text: list(route.domains).join(', '),
                })));
                setPresetFields(list(model.value.presets));
            }
        }, [model.value]);
        function refresh() {
            roster.reload();
            if (caps.diagnostics) diagnostics.reload();
        }
        async function discover() {
            setDiscovering(true);
            setMessage(null);
            try {
                await request('/accounts/discover', 'POST', {});
                setMessage({ type: 'success', text: t('Discovery queued. Refresh status to check the latest connection and accounts.') });
                refresh();
                window.clearTimeout(timer.current);
                timer.current = window.setTimeout(refresh, 4000);
            } catch (error) {
                setMessage({ type: 'error', text: errorMessage(error) });
            } finally {
                setDiscovering(false);
            }
        }
        function editRoute(position, update) {
            setRouteFields((old) => replaceAt(old, position, update));
        }
        function editPreset(position, update) {
            setPresetFields((old) => replaceAt(old, position, update));
        }
        const routes = list(routeFields);
        const normalized = routes.map(({ domains_text, ...route }) => ({ ...route, domains: words(domains_text) }));
        const incomplete = normalized.some((route) => !route.brand_id || !route.domains.length || !list(route.accounts).length);
        const presets = list(presetFields);
        const presetsIncomplete = presets.some((pr) => !String(pr.name || '').trim() || !list(pr.account_ids).length);
        const allDiscoveredChannels = flattenAccounts(roster.data);
        return h(Fragment, null,
            h(Panel, { title: t('Ocoya connection'), description: t('Discover the brands and social channels available to this WordPress site.'),
                tools: h('div', { className: 'cgms-actions' },
                    h(Button, { icon: 'update', onClick: refresh }, t('Refresh status')),
                    h(Button, { primary: true, icon: 'search', onClick: discover, disabled: discovering || configured === false },
                        t(discovering ? 'Queueing…' : 'Discover accounts'))) },
                h('div', { className: 'cgms-connection' }, h(Badge, { status: configured === false ? 'key required' : health.checked_at
                    ? (health.connected ? 'connected' : 'failed') : 'unchecked' }),
                    health.checked_at && h('span', null, t('Last checked') + ' ' + displayDate(health.checked_at)),
                    Number(health.latency_ms) > 0 && h('span', null, health.latency_ms + ' ms')),
                h(OcoyaKey, {status:keyStatus}),
                health.error && h(Notice, { type: 'error' }, phrase(health.error)),
                message && h(Notice, { type: message.type }, message.text),
                h('details', { className: 'cgms-disclosure', open: configured === false || undefined }, h('summary', null, t('Connect Ocoya')),
                    h('ol', { className: 'cgms-list' },
                        h('li', null, t('Connect your social profiles to a brand in Ocoya.')),
                        h('li', null, t('Paste your key above and choose Save and test.')),
                        h('li', null, t('After verification, select the discovered accounts for each domain.'))))),
            h(Panel, { title: t('Discovered accounts') },
                h(LoadState, { query: roster }, () => brands.length ? h('div', { className: 'cgms-grid cgms-grid-two' }, brands.map((brand) =>
                    h('article', { className: 'cgms-preview-card', key: brand.id },
                        h('div', { className: 'cgms-preview-head' }, h('strong', null, brand.name || brand.id),
                            h('small', null, list(brand.channels).length + ' ' + t('channels'))),
                        h('ul', { className: 'cgms-activity' }, list(brand.channels).map((account) =>
                            h('li', { key: account.id }, h('span', null, account.name || account.id), h(Badge, { status: account.platform })))))))
                    : h(Empty, { title: t('No social accounts discovered'), description: t('Connect Ocoya and run discovery to load your brands and channels.'), icon: 'share' }))),
            h(SettingsContent, { model }, () => h(Fragment, null,
                h(Panel, { title: t('Domain routes'),
                    description: t('Match article hostnames to an Ocoya brand and its channels. Use * as a fallback route.'),
                    tools: h(Button, { icon: 'plus-alt2', disabled: !brands.length, onClick: () => setRouteFields((old) => [
                        ...list(old), { brand_id: '', domains: [], domains_text: '', accounts: [], enabled: true, timezone: '', hashtags: '', template: '' },
                    ]) }, t('Add route')) },
                    routes.length ? h('div', { className: 'cgms-stack' }, routes.map((route, index) => {
                        const brand = brands.find((candidate) => String(candidate.id) === String(route.brand_id));
                        const channels = list(brand && brand.channels);
                        const brandOptions = [['', 'Choose a brand'], ...brands.map((entry) => [String(entry.id), entry.name || String(entry.id)])];
                        if (route.brand_id && !brand) brandOptions.push([route.brand_id, route.brand_id]);
                        return h('article', { key: index, className: 'cgms-section' },
                            h('div', { className: 'cgms-section-head' }, h('h3', null, route.domains_text || t('New domain route')),
                                h(Button, { icon: 'trash', onClick: () => setRouteFields((old) => removeAt(old, index)) }, t('Remove route'))),
                            h(Check, { label: t('Enable route'), checked: route.enabled !== false, onChange: (value) => editRoute(index, { enabled: value }) }),
                            h('div', { className: 'cgms-grid cgms-grid-two' },
                                h(Select, { label: t('Ocoya brand'), options: brandOptions, value: route.brand_id,
                                    onChange: (value) => editRoute(index, { brand_id: value, accounts: [] }) }),
                                h(Text, { label: t('Hostnames'), value: route.domains_text, onChange: (value) => editRoute(index, { domains_text: value }),
                                    placeholder: 'example.com, news.example.com' }),
                                h(Text, { label: t('Brand time zone'), value: route.timezone, onChange: (value) => editRoute(index, { timezone: value }),
                                    placeholder: 'America/New_York' }),
                                h(Text, { label: t('Brand hashtags'), value: Array.isArray(route.hashtags) ? route.hashtags.join(' ') : route.hashtags,
                                    onChange: (value) => editRoute(index, { hashtags: value }), placeholder: '#YourBrand' })),
                            h(Text, { label: t('Brand caption template'), multiline: true, value: route.template, onChange: (value) => editRoute(index, { template: value }) }),
                            h('fieldset', { className: 'cgms-fieldset' }, h('legend', null, t('Destination channels')),
                                channels.length ? channels.map((channel) => h(Check, { key: channel.id,
                                    label: (channel.name || channel.id) + ' · ' + phrase(channel.platform), checked: list(route.accounts).some((account) => String(account.id) === String(channel.id)),
                                    onChange: (value) => editRoute(index, { accounts: value ? [...list(route.accounts), { id: String(channel.id), platform: channel.platform }]
                                        : list(route.accounts).filter((account) => String(account.id) !== String(channel.id)) }) }))
                                    : h('p', null, t('Choose a discovered brand to select its channels.'))));
                    })) : h(Empty, { title: t('No domain routes configured'), icon: 'admin-site-alt3' }),
                    h('div', { className: 'cgms-actions cgms-actions-end' },
                        h(SaveButton, { model, fields: { routes: normalized }, disabled: incomplete }))),
                h(Panel, { title: t('Channel presets'),
                    description: t('Save reusable platform groups for one-click selection in the post editor.'),
                    tools: h(Button, { icon: 'plus-alt2', disabled: !brands.length, onClick: () => setPresetFields((old) => [
                        ...list(old), { id: rowId('preset'), name: '', brand_id: brands.length === 1 ? String(brands[0].id) : '', account_ids: [] },
                    ]) }, t('Add preset')) },
                    presets.length ? h('div', { className: 'cgms-stack' }, presets.map((preset, index) => {
                        const brand = preset.brand_id ? brands.find((candidate) => String(candidate.id) === String(preset.brand_id)) : null;
                        const channels = preset.brand_id
                            ? list(brand && brand.channels).map((ch) => ({ ...ch, id: String(ch.id), brand_name: brand?.name || String(brand?.id || '') }))
                            : allDiscoveredChannels;
                        const brandOptions = [['', 'All brands'], ...brands.map((entry) => [String(entry.id), entry.name || String(entry.id)])];
                        if (preset.brand_id && !brand) brandOptions.push([String(preset.brand_id), String(preset.brand_id)]);
                        return h('article', { key: preset.id || index, className: 'cgms-section' },
                            h('div', { className: 'cgms-section-head' }, h('h3', null, preset.name || t('New preset')),
                                h(Button, { icon: 'trash', onClick: () => setPresetFields((old) => removeAt(old, index)) }, t('Remove preset'))),
                            h('div', { className: 'cgms-grid cgms-grid-two' },
                                h(Text, { label: t('Preset name'), value: preset.name, placeholder: t('e.g. Gaming News'),
                                    onChange: (value) => editPreset(index, { name: value }) }),
                                h(Select, { label: t('Ocoya brand'), options: brandOptions, value: preset.brand_id || '',
                                    onChange: (value) => {
                                        if (!value) {
                                            editPreset(index, { brand_id: '' });
                                            return;
                                        }
                                        const chosenBrand = brands.find((candidate) => String(candidate.id) === String(value));
                                        const validIds = new Set(list(chosenBrand && chosenBrand.channels).map((ch) => String(ch.id)));
                                        editPreset(index, {
                                            brand_id: value,
                                            account_ids: list(preset.account_ids).map(String).filter((id) => validIds.has(id)),
                                        });
                                    } })),
                            h('fieldset', { className: 'cgms-fieldset' }, h('legend', null, t('Included channels')),
                                channels.length ? channels.map((channel) => h(Check, { key: channel.id,
                                    label: (channel.name || channel.id) + ' · ' + phrase(channel.platform) + (!preset.brand_id && channel.brand_name ? ' · ' + channel.brand_name : ''),
                                    checked: list(preset.account_ids).map(String).includes(channel.id),
                                    onChange: (checked) => editPreset(index, {
                                        account_ids: checked
                                            ? Array.from(new Set([...list(preset.account_ids).map(String), channel.id]))
                                            : list(preset.account_ids).map(String).filter((id) => id !== channel.id),
                                    }) }))
                                    : h('p', null, preset.brand_id ? t('No channels found for this brand.') : t('Discover accounts above to select channels.'))));
                    })) : h(Empty, { title: t('No channel presets configured'), icon: 'share' }),
                    h('div', { className: 'cgms-actions cgms-actions-end' },
                        h(SaveButton, { model, fields: { presets }, disabled: presetsIncomplete }))))));
    }

    const ruleFields = [
        'post_type', 'category', 'tag', 'taxonomy', 'author', 'domain', 'brand', 'channel', 'content_score', 'review_score',
        'sponsored', 'syndicated', 'status', 'subject', 'subjects', 'subject_type', 'field',
    ];
    const operatorOptions = [
        ['equals', 'Equals'], ['not_equals', 'Does not equal'], ['contains', 'Contains'], ['not_contains', 'Does not contain'],
        ['starts_with', 'Starts with'], ['ends_with', 'Ends with'], ['in', 'Is one of'], ['not_in', 'Is none of'], ['exists', 'Exists'],
        ['not_exists', 'Does not exist'], ['gt', 'Greater than'], ['gte', 'Greater than or equal'], ['lt', 'Less than'], ['lte', 'Less than or equal'],
    ];
    const newCondition = () => ({ field: 'post_type', operator: 'equals', value: '' });

    function PreviewTester({ settings, label }) {
        const [postId, setPostId] = useState('');
        const [preview, setPreview] = useState(null);
        const [busy, setBusy] = useState(false);
        const [error, setError] = useState('');
        async function test(event) {
            event.preventDefault();
            if (!postId) return;
            setBusy(true);
            setError('');
            setPreview(null);
            try {
                const result = await request('/posts/' + postId + '/preview', 'POST', { settings, overrides: { enabled: true } });
                setPreview(result);
            } catch (failure) {
                setError(errorMessage(failure));
            } finally {
                setBusy(false);
            }
        }
        return h(Panel, { title: label, description: t('Test the current changes against an editable WordPress post before saving.') },
            h('form', { className: 'cgms-actions cgms-schedule-row', onSubmit: test },
                h(NumberField, { label: t('WordPress post ID'), min: 1, step: 1, value: postId, onChange: setPostId, required: true }),
                h(Button, { primary: true, type: 'submit', icon: 'visibility', disabled: busy || !postId }, t(busy ? 'Testing…' : 'Run preview'))),
            error && h(Notice, { type: 'error' }, error),
            preview && h(Fragment, null, h('h3', null, (preview.post || {}).title), h(Plan, { plan: preview.plan || preview })));
    }

    function Rules() {
        const model = useSettings();
        const accounts = useRequest('/accounts');
        const channels = flattenAccounts(accounts.data);
        const rules = list(model.value && model.value.rules);
        function edit(position, changes) {
            putSetting(model, 'rules', replaceAt(rules, position, changes));
        }
        const normalized = rules.map((rule) => ({
            ...rule, actions: Object.fromEntries(Object.entries(rule.actions || {}).filter(([key, value]) =>
                value !== '' && value !== null && value !== undefined && (key !== 'account_ids' || list(value).length > 0))),
        }));
        return h(SettingsContent, { model }, () => h(Fragment, null,
            h(Panel, { title: t('Rule builder'), description: t('Conditions match a post and destination. Lower priority numbers run first.'),
                tools: h(Button, { icon: 'plus-alt2', onClick: () => putSetting(model, 'rules', [...rules, {
                    id: rowId('rule'), name: '', enabled: true, priority: (rules.length + 1) * 10, match: 'all',
                    conditions: [newCondition()], actions: {},
                }]) }, t('Add rule')) },
                !rules.length && h(Empty, { title: t('No publishing rules configured'), description: t('Add a rule to route or customize posts by attributes such as type, category, domain, and score.'), icon: 'filter' }),
                h('div', { className: 'cgms-stack' }, rules.map((rule, index) => {
                    const conditions = list(rule.conditions);
                    const actions = rule.actions || {};
                    const updateAction = (key, value) => edit(index, { actions: { ...actions, [key]: value } });
                    return h('article', { className: 'cgms-section', key: rule.id || index },
                        h('div', { className: 'cgms-section-head' }, h('h3', null, rule.name || t('New rule')),
                            h(Button, { icon: 'trash', onClick: () => putSetting(model, 'rules', removeAt(rules, index)) }, t('Remove rule'))),
                        h(Check, { label: t('Enable rule'), checked: rule.enabled !== false, onChange: (value) => edit(index, { enabled: value }) }),
                        h('div', { className: 'cgms-grid cgms-grid-three' },
                            h(Text, { label: t('Rule name'), value: rule.name, onChange: (value) => edit(index, { name: value }) }),
                            h(NumberField, { label: t('Priority'), value: rule.priority, onChange: (value) => edit(index, { priority: value }) }),
                            h(Select, { label: t('Match'), value: rule.match, options: [['all', 'All conditions'], ['any', 'Any condition']],
                                onChange: (value) => edit(index, { match: value }) })),
                        h('h4', null, t('Conditions')),
                        conditions.map((condition, conditionIndex) => {
                            const base = String(condition.field || 'post_type').split(':')[0];
                            const update = (values) => edit(index, { conditions: replaceAt(conditions, conditionIndex, values) });
                            const custom = ['field', 'taxonomy'].includes(base);
                            const hasValue = !['exists', 'not_exists'].includes(condition.operator);
                            const isList = ['in', 'not_in'].includes(condition.operator);
                            return h('div', { className: 'cgms-condition', key: conditionIndex },
                                h(Select, { label: t('Condition field'), value: base, onChange: (value) => update({ field: value }), options: ruleFields.map((field) => [field, phrase(field)]) }),
                                custom && h(Text, { label: t(base === 'field' ? 'Field mapping key' : 'Taxonomy slug'), value: String(condition.field || '').split(':')[1] || '',
                                    onChange: (value) => update({ field: base + ':' + value }) }),
                                h(Select, { label: t('Operator'), value: condition.operator, options: operatorOptions, onChange: (value) => update({ operator: value }) }),
                                hasValue && h(Text, { label: t(isList ? 'Values, separated by commas' : 'Value'),
                                    value: Array.isArray(condition.value) ? condition.value.join(', ') : condition.value, onChange: (value) => update({ value }) }),
                                h(Button, { icon: 'no-alt', onClick: () => edit(index, { conditions: removeAt(conditions, conditionIndex) }),
                                    'aria-label': t('Remove condition') }));
                        }),
                        h(Button, { icon: 'plus-alt2', onClick: () => edit(index, { conditions: [...conditions, newCondition()] }) }, t('Add condition')),
                        h('h4', null, t('Actions')),
                        h('div', { className: 'cgms-grid cgms-grid-three' },
                            h(Select, { label: t('Publishing'), value: actions.enabled == null ? '' : String(actions.enabled),
                                options: [['', 'No change'], ['true', 'Enable'], ['false', 'Disable']],
                                onChange: (value) => updateAction('enabled', value === '' ? null : value === 'true') }),
                            h(Select, { label: t('Mode'), value: actions.mode, options: [['', 'No change'], ...modeOptions], onChange: (value) => updateAction('mode', value) }),
                            h(NumberField, { label: t('Delay in minutes'), value: actions.delay, onChange: (value) => updateAction('delay', value) })),
                        h(Text, { label: t('Replace caption template'), multiline: true, value: actions.template, onChange: (value) => updateAction('template', value) }),
                        channels.length > 0 && h('fieldset', { className: 'cgms-fieldset' }, h('legend', null, t('Restrict destinations')),
                            channels.map((channel) => h(Check, { key: channel.id, label: channel.name + ' · ' + channel.brand_name,
                                checked: list(actions.account_ids).map(String).includes(channel.id),
                                onChange: (enabled) => updateAction('account_ids', enabled ? [...list(actions.account_ids), channel.id]
                                    : list(actions.account_ids).filter((id) => String(id) !== channel.id)) }))));
                })),
                h('div', { className: 'cgms-actions cgms-actions-end' }, h(SaveButton, { model, fields: { rules: normalized } }))),
            h(PreviewTester, { settings: { rules: normalized }, label: t('Test rules') })));
    }

    const starterTemplates = [
        { id: 'starter-headline', name: 'Headline and link', body: '{headline}\n\n{article_url}' },
        { id: 'starter-summary', name: 'Summary and link', body: '{headline}\n\n{description}\n\n{article_url}' },
        { id: 'starter-review', name: 'Review', body: '{headline}\n[if review_score]Score {review_score}\n[/if]\n{article_url}' },
        { id: 'starter-hashtags', name: 'Brand hashtags', body: '{headline}\n\n{article_url}\n[if hashtags]{hashtags}[/if]' },
        { id: 'starter-subjects', name: 'Nexus subjects', body: '{headline}\n\n{article_url}\n[if subject_hashtags]{subject_hashtags}[/if]' },
    ];
    const templateVariables = [
        'headline', 'description', 'excerpt', 'meta_description', 'article_url', 'canonical_url', 'author', 'category', 'tags', 'hashtags',
        'review_score', 'product_name', 'title_name', 'title_type', 'creators', 'series', 'platforms', 'game_name', 'publisher', 'developer', 'release_date', 'brand', 'domain', 'tldr_1', 'tldr_2',
        'tldr_3', 'publication_date', 'subject', 'subjects', 'subject_hashtags',
    ];

    function Templates() {
        const model = useSettings();
        const upload = useRef(null);
        const [selected, setSelected] = useState('');
        const [transfer, setTransfer] = useState(null);
        const saved = list(model.value && model.value.templates);
        const template = (model.value || {}).template || '';
        const choice = [...starterTemplates, ...saved].find((entry) => entry.id === selected);
        function saveCopy() {
            const copy = { id: rowId('template'), name: t('New template'), body: template };
            putSetting(model, 'templates', [...saved, copy]);
            setSelected(copy.id);
        }
        function editChoice(values) {
            putSetting(model, 'templates', saved.map((item) => item.id === selected ? { ...item, ...values } : item));
        }
        async function importFile(event) {
            const file = event.target.files && event.target.files[0];
            event.target.value = '';
            if (!file) return;
            try {
                if (file.size > 250000) throw new Error(t('Choose a template file smaller than 250 KB.'));
                const data = JSON.parse(await file.text());
                const records = Array.isArray(data) ? data : data.templates;
                if (!Array.isArray(records) || !records.length ||
                    records.some((entry) => !entry || typeof entry.name !== 'string' || !entry.name.trim() || typeof entry.body !== 'string')) {
                    throw new Error(t('Use a template export containing template names and caption bodies.'));
                }
                const imported = records.map((entry) => ({ id: rowId('template'), name: entry.name, body: entry.body }));
                putSetting(model, 'templates', [...saved, ...imported]);
                setSelected(imported[0].id);
                setTransfer({ type: 'success', text: t('Templates imported into the editor. Save changes to keep them.') });
            } catch (error) {
                setTransfer({ type: 'error', text: errorMessage(error) });
            }
        }
        const custom = choice && saved.some((entry) => entry.id === choice.id);
        return h(SettingsContent, { model }, () => h(Fragment, null,
            h('div', { className: 'cgms-grid cgms-grid-two' },
                h(Panel, { title: t('Default caption'), description: t('Set the default caption format for social releases.') },
                    h(Text, { label: t('Caption template'), value: template, multiline: true, rows: 7,
                        onChange: (value) => putSetting(model, 'template', value) }),
                    h('details', { className: 'cgms-disclosure' }, h('summary', null, t('Insert a template variable')),
                        h('div', { className: 'cgms-token-list' }, templateVariables.map((variable) => h(Button, {
                            key: variable, onClick: () => putSetting(model, 'template', template + '{' + variable + '}'),
                        }, '{' + variable + '}'))),
                        h('p', null, t('Use conditional blocks to show text only when a variable has a value.')),
                        h('pre', null, '[if review_score]Score {review_score}[else]Read the review[/if]')),
                    h('div', { className: 'cgms-actions' }, h(Button, { icon: 'plus-alt2', onClick: saveCopy }, t('Save a copy to the library')))),
                h(Panel, { title: t('Template library'), description: t('Pick a starter or save reusable captions for future releases.') },
                    h(Select, { label: t('Template'), value: selected, onChange: setSelected,
                        options: [['', 'Choose a template'], ...starterTemplates.map((entry) => [entry.id, entry.name]), ...saved.map((entry) => [entry.id, entry.name || 'Untitled template'])] }),
                    choice && (custom ? h(Fragment, null,
                        h(Text, { label: t('Template name'), value: choice.name, onChange: (value) => editChoice({ name: value }) }),
                        h(Text, { label: t('Template body'), multiline: true, value: choice.body, onChange: (value) => editChoice({ body: value }) }))
                        : h('pre', { className: 'cgms-template-source' }, choice.body)),
                    choice && h('div', { className: 'cgms-actions' },
                        h(Button, { onClick: () => putSetting(model, 'template', choice.body) }, t('Use as default')),
                        custom && h(Button, { icon: 'trash', onClick: () => {
                            putSetting(model, 'templates', saved.filter((entry) => entry.id !== selected));
                            setSelected('');
                        } }, t('Remove from library'))),
                    h('div', { className: 'cgms-actions' },
                        h(Button, { icon: 'upload', onClick: () => upload.current.click() }, t('Import JSON')),
                        h(Button, { icon: 'download', disabled: !saved.length, onClick: () => download('social-publisher-templates.json', { version: 1, templates: saved }) },
                            t('Export JSON')),
                        h('input', { ref: upload, type: 'file', accept: '.json,application/json', hidden: true, onChange: importFile })),
                    transfer && h(Notice, { type: transfer.type }, transfer.text))),
            h('div', { className: 'cgms-actions cgms-actions-end' }, h(SaveButton, { model, fields: { template, templates: saved },
                disabled: saved.some((entry) => !String(entry.name || '').trim()) })),
            h(PreviewTester, { settings: { template }, label: t('Test default caption') })));
    }

    function AI() {
        const model = useSettings();
        const diagnostics = useRequest(caps.diagnostics ? '/diagnostics' : null);
        return h(SettingsContent, { model }, (value) => {
            const ai = value.ai || {};
            const set = (field, input) => putSetting(model, 'ai', { ...ai, [field]: input });
            const number = (field, label, props) => h(NumberField, { label: t(label), value: ai[field], onChange: (input) => set(field, input), ...props });
            return h(Fragment, null,
                h(Panel, { title: t('Providers and models'), description: t('Choose a provider and model for social copy generation.') },
                    h(Check, { label: t('Enable AI features'), checked: ai.enabled, onChange: (input) => set('enabled', input) }),
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        h(Select, { label: t('Provider'), value: ai.provider, options: [['openai', 'OpenAI'], ['deepseek', 'DeepSeek'], ['gemini', 'Gemini'],
                            ['openrouter', 'OpenRouter'], ['local', 'Local OpenAI-compatible endpoint']], onChange: (input) => set('provider', input) }),
                        h(Text, { label: t('Model'), value: ai.model, onChange: (input) => set('model', input) }),
                        number('temperature', 'Temperature', { step: 0.1, max: 2 }),
                        number('max_tokens', 'Maximum output tokens', { min: 32, max: 2048 }),
                        number('timeout', 'Request timeout in seconds', { min: 3, max: 60 })),
                    h(Notice, null, t('Set the provider key in wp-config.php using'), ' ', h('code', null, 'CGM_SP_AI_KEY'),
                        '. ', t('For a local provider, set the endpoint using'), ' ', h('code', null, 'CGM_SP_AI_ENDPOINT'), '.')),
                h(Panel, { title: t('Editorial defaults') },
                    h(Text, { label: t('Brand voice'), value: ai.voice, multiline: true, onChange: (input) => set('voice', input) }),
                    h(Text, { label: t('Instructions'), value: ai.instructions, multiline: true, onChange: (input) => set('instructions', input) }),
                    h(Check, { label: t('Allow unpublished content'), help: t('When enabled, AI requests can include unpublished WordPress content.'),
                        checked: ai.allow_unpublished, onChange: (input) => set('allow_unpublished', input) })),
                h(Panel, { title: t('Usage controls'),
                    description: diagnostics.data ? t('Estimated usage this month') + ' · $' + Number(diagnostics.data.ai_usage || 0).toFixed(4) : undefined },
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        number('monthly_limit', 'Monthly spending limit (USD)', { step: 0.01 }),
                        number('article_limit', 'Requests per article', { min: 1, max: 100 }),
                        number('input_price', 'Input tokens per million (USD)', { step: 0.000001 }),
                        number('output_price', 'Output tokens per million (USD)', { step: 0.000001 }))),
                h('div', { className: 'cgms-actions cgms-actions-end' }, h(SaveButton, { model, fields: { ai } })));
        });
    }

    function Logs() {
        const model = usePaged('/logs', { level: '', post_id: '' });
        return h(Panel, { title: t('Activity log'), description: t('Review queue activity, configuration changes, and provider errors.'),
            tools: h(Button, { icon: 'update', onClick: model.query.reload }, t('Refresh')) },
            h('div', { className: 'cgms-filters' },
                h(Text, { label: t('Search'), type: 'search', value: model.search, onChange: model.setSearch, placeholder: t('Log message') }),
                h(Select, { label: t('Level'), value: model.filters.level, options: [['', 'All levels'], ['info', 'Info'], ['warning', 'Warning'], ['error', 'Error'], ['debug', 'Debug']],
                    onChange: (value) => model.update('level', value) }),
                h(NumberField, { label: t('Post ID'), min: 1, value: model.filters.post_id, onChange: (value) => model.update('post_id', value) })),
            h(LoadState, { query: model.query }, (data) => {
                const rows = items(data);
                if (!rows.length) return h(Empty, { title: t('No matching log entries'), icon: 'editor-ul' });
                return h(Fragment, null,
                    h(DataTable, { label: t('Activity log'), rows, columns: [t('Time'), t('Level'), t('Post'), t('Event')], render: (row) => [
                        displayDate(row.created_at || row.created_gmt || row.logged_at), h(Badge, { status: row.level }),
                        row.edit_url ? h('a', { href: row.edit_url }, row.post_title || ('#' + row.post_id)) : (Number(row.post_id) ? '#' + row.post_id : '–'),
                        h('span', { className: 'cgms-log-message' }, row.message),
                    ] }),
                    h(Paginate, { data, page: model.page, onPage: model.setPage }));
            }));
    }

    function Facts({ entries }) {
        return h('dl', { className: 'cgms-facts' }, entries.map(([label, value]) =>
            h(Fragment, { key: label }, h('dt', null, t(label)), h('dd', null, value == null || value === '' ? '–' : value))));
    }

    function Diagnostics() {
        const query = useRequest('/diagnostics');
        const toggle = (active) => h(Badge, { status: active ? 'enabled' : 'disabled' });
        return h(LoadState, { query }, (data) => {
            const connection = data.connection || {};
            const queue = data.queue || {};
            return h(Fragment, null,
                h(Panel, { title: t('System status'), description: t('Review WordPress, the publishing worker, and the Ocoya connection.'),
                    tools: h('div', { className: 'cgms-actions' },
                        h(Button, { icon: 'update', onClick: query.reload }, t('Refresh')),
                        h(Button, { primary: true, icon: 'download', onClick: () => download('social-publisher-diagnostics.json', data) }, t('Export report'))) },
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        h('section', { className: 'cgms-section' }, h('h3', null, t('Environment')), h(Facts, { entries: [
                            ['WordPress', data.wordpress], ['PHP', data.php], ['Database schema', data.schema], ['Time zone', data.timezone],
                            ['REST API', toggle(data.rest)], ['Persistent object cache', toggle(data.object_cache)], ['Redis extension', toggle(data.redis_extension)],
                        ] })),
                        h('section', { className: 'cgms-section' }, h('h3', null, t('Publishing worker')), h(Facts, { entries: [
                            ['Action Scheduler', toggle(data.action_scheduler)], ['External cron configured', toggle(data.external_cron)],
                            ['Pending jobs', queue.pending], ['Oldest due job', displayDate(queue.oldest)],
                            ['AI usage this month', '$' + Number(data.ai_usage || 0).toFixed(4)],
                        ] })))),
                h(Panel, { title: t('Ocoya and destinations') },
                    h(Facts, { entries: [
                        ['API key configuration', h(Badge, { status: data.key_configured ? 'configured' : 'key required' })],
                        ['Connection', h(Badge, { status: connection.checked_at ? (connection.connected ? 'connected' : 'failed') : 'unchecked' })],
                        ['Last checked', displayDate(connection.checked_at)], ['Latency', connection.latency_ms != null ? connection.latency_ms + ' ms' : '–'],
                        ['Last connection error', connection.error], ['Discovered brands', data.brands], ['Discovered channels', data.channels],
                    ] }),
                    data.capabilities && h('details', { className: 'cgms-disclosure' },
                        h('summary', null, t('Provider capabilities')), h('pre', null, JSON.stringify(data.capabilities, null, 2)))),
                h(Panel, { title: t('Integrations'), description: t('Optional plugins and hooks detected on this site.') },
                    h(Facts, { entries: Object.entries(data.integrations || {}).map(([name, active]) => [phrase(name), toggle(active)]) })));
        });
    }

    function Settings() {
        const model = useSettings();
        const accountQuery = useRequest('/accounts');
        const [platformName, setPlatformName] = useState('');
        const [descriptionPriority, setDescriptionPriority] = useState('');
        const [imagePriority, setImagePriority] = useState('');
        useEffect(() => {
            const value = model.value;
            if (!value) return;
            setDescriptionPriority(list(value.description_priority).join(', '));
            setImagePriority(list(value.image_priority).join(', '));
        }, [model.query.data]);
        return h(SettingsContent, { model }, (value) => {
            const set = (field, input) => putSetting(model, field, input);
            const number = (field, label, props) => h(NumberField, { label: t(label), value: value[field], onChange: (input) => set(field, input), ...props });
            const available = Array.from(new Set([...flattenAccounts(accountQuery.data).map((account) => account.platform),
                ...Object.keys(value.platforms || {})].filter(Boolean)));
            const platform = (value.platforms || {})[platformName] || {};
            const editPlatform = (field, input) => set('platforms', { ...value.platforms, [platformName]: { ...platform, [field]: input } });
            const fieldKeys = Array.from(new Set([
                'meta_description', 'social_description', 'canonical_url', 'sponsored', 'syndicated', 'content_score', 'review_score',
                'product_name', 'title_name', 'title_type', 'creators', 'series', 'platforms', 'game_name', 'publisher', 'developer', 'release_date', 'tldr_1', 'tldr_2', 'tldr_3', ...Object.keys(value.fields || {}),
            ]));
            const fields = {
                enabled: value.enabled, mode: value.mode, ownership: value.ownership, drafts: value.drafts, post_types: value.post_types,
                debounce: value.debounce, delay: value.delay, allow_media: value.allow_media, fallback_image: value.fallback_image,
                type_images: value.type_images, description_priority: words(descriptionPriority), image_priority: words(imagePriority),
                fields: value.fields, platforms: value.platforms, retention: value.retention, batch_size: value.batch_size,
                concurrency: value.concurrency, max_retries: value.max_retries, email: value.email, subjects: value.subjects,
            };
            const subjects = value.subjects || {};
            const setSubject = (field, input) => set('subjects', { ...subjects, [field]: input });
            return h(Fragment, null,
                h(Panel, { title:t('Ocoya API key'), description:t('Manage your connection and discover social accounts.'), tools:h(Button,{onClick:()=>{window.location.hash='accounts';}}, t('Manage API key')) }),
                h(RecallPolicy),
                  h(Panel, { title: t('Publishing defaults') },
                    h(Check, { label: t('Enable social publishing'), checked: value.enabled, onChange: (input) => set('enabled', input) }),
                    h(Check, { label: t('Prepare social drafts for eligible WordPress drafts'), checked: value.drafts, onChange: (input) => set('drafts', input) }),
                    h('fieldset', { className: 'cgms-fieldset' }, h('legend', null, t('WordPress post types')),
                        Object.entries(postTypes).map(([type, title]) => h(Check, { key: type, label: title, checked: list(value.post_types).includes(type),
                            onChange: (input) => set('post_types', input ? [...list(value.post_types), type] : list(value.post_types).filter((current) => current !== type)) }))),
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        h(Select, { label: t('Default mode'), value: value.mode, options: modeOptions, onChange: (input) => set('mode', input) }),
                        h(Select, { label: t('Remote edits'), value: value.ownership, options: [['preserve', 'Preserve remote edits'],
                            ['wordpress', 'Use WordPress as source'], ['conflict', 'Flag conflicts for review']], onChange: (input) => set('ownership', input) }),
                        number('delay', 'Default social delay in minutes'), number('debounce', 'Edit debounce in seconds', { max: 600 }))),
                h(Panel, { title: t('Media and metadata'), description: t('Configure fallback media and map custom WordPress metadata to template variables.') },
                    h(Check, { label: t('Allow Ocoya to fetch images before publication or embargo expiry'), checked: value.allow_media, onChange: (input) => set('allow_media', input) }),
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        number('fallback_image', 'Fallback image attachment ID'),
                        h(Text, { label: t('Description source priority'), value: descriptionPriority, onChange: setDescriptionPriority,
                            help: t('List source keys in priority order, separated by commas.') }),
                        h(Text, { label: t('Image source priority'), value: imagePriority, onChange: setImagePriority,
                            help: t('List source keys in priority order, separated by commas.') })),
                    h('details', { className: 'cgms-disclosure' }, h('summary', null, t('Post type image fallbacks')),
                        h('div', { className: 'cgms-grid cgms-grid-two' }, Object.entries(postTypes).map(([type, title]) => h(NumberField, {
                            key: type, label: title, value: (value.type_images || {})[type], onChange: (input) => set('type_images', { ...value.type_images, [type]: input }),
                        })))),
                    h('details', { className: 'cgms-disclosure' }, h('summary', null, t('Metadata fields')),
                        h('div', { className: 'cgms-grid cgms-grid-two' }, fieldKeys.map((field) => h(Text, {
                            key: field, label: phrase(field), value: (value.fields || {})[field], onChange: (input) => set('fields', { ...value.fields, [field]: input }),
                        }))))),
                h(Panel, { title: t('Subjects and tags (CGM Nexus)'), description: t('Pull the subjects an article is classified with from CGM Nexus for caption variables, hashtags and rules.') },
                    !nexusAvailable && h(Notice, { type: 'warning' }, t('CGM Nexus is not active on this site. WordPress tags remain the fallback source.')),
                    h(Check, { label: t('Use CGM Nexus subjects'), checked: subjects.enabled !== false, onChange: (input) => setSubject('enabled', input) }),
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        h(Select, { label: t('Hashtag source'), value: subjects.source || 'nexus',
                            options: [['nexus', 'Nexus subjects, falling back to tags'], ['both', 'Nexus subjects and WordPress tags'], ['tags', 'WordPress tags only']],
                            onChange: (input) => setSubject('source', input) }),
                        h(NumberField, { label: t('Maximum subjects'), min: 1, max: 50, value: subjects.limit, onChange: (input) => setSubject('limit', input) }),
                        h(Text, { label: t('Subject types'), value: list(subjects.types).join(', '),
                            help: t('Optional list such as game, topic, company. Leave empty for all types.'),
                            onChange: (input) => setSubject('types', words(input)) })),
                    h(Check, { label: t('Include inherited subjects'), help: t('Add subjects inherited from the relationship graph, not only editor choices.'),
                        checked: !!subjects.include_inherited, onChange: (input) => setSubject('include_inherited', input) }),
                    h(Check, { label: t('Add subject hashtags to {hashtags}'), checked: subjects.hashtags !== false, onChange: (input) => setSubject('hashtags', input) }),
                    h('p', null, t('Template variables:'), ' ', h('code', null, '{subject}'), ', ', h('code', null, '{subjects}'), ', ', h('code', null, '{subject_hashtags}'), '. ',
                        t('Rules can match subject, subjects and subject_type.'))),
                h(Panel, { title: t('Platform defaults') },
                    h(Select, { label: t('Platform'), value: platformName, options: [['', 'Choose a platform'], ...available.map((name) => [name, phrase(name)])],
                        onChange: setPlatformName }),
                    !available.length && h('p', null, t('Discover social accounts to list the available platforms.')),
                    platformName && h(Fragment, null,
                        h(Check, { label: t('Enable platform'), checked: platform.enabled !== false, onChange: (input) => editPlatform('enabled', input) }),
                        h(Check, { label: t('Require media'), checked: platform.requires_media, onChange: (input) => editPlatform('requires_media', input) }),
                        h('div', { className: 'cgms-grid cgms-grid-three' },
                            h(NumberField, { label: t('Caption character limit'), value: platform.character_limit, onChange: (input) => editPlatform('character_limit', input) }),
                            h(NumberField, { label: t('Additional delay in minutes'), value: platform.delay, onChange: (input) => editPlatform('delay', input) }),
                            h(Select, { label: t('Media type'), value: platform.media_type || 'any', options: [['any', 'Any'], ['image', 'Image'], ['video', 'Video']],
                                onChange: (input) => editPlatform('media_type', input) })),
                        h(Text, { label: t('Platform caption template'), value: platform.template, multiline: true, onChange: (input) => editPlatform('template', input) }))),
                h(Panel, { title: t('Queue and retention') },
                    h('div', { className: 'cgms-grid cgms-grid-two' },
                        number('batch_size', 'Batch size', { min: 1, max: 100 }), number('concurrency', 'Concurrency', { min: 1, max: 10 }),
                        number('max_retries', 'Maximum retries', { min: 1, max: 12 }), number('retention', 'Log retention in days', { min: 1, max: 365 })),
                    h(Check, { label: t('Email administrators about publishing failures'), checked: value.email, onChange: (input) => set('email', input) })),
                h('div', { className: 'cgms-actions cgms-actions-end' }, h(SaveButton, { model, fields })));
        });
    }

    if (wp.element.createRoot) wp.element.createRoot(mount).render(h(App));
    else wp.element.render(h(App), mount);
})(window.wp, window.CGMSP || {});
