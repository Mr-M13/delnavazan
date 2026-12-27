/**
 * Phase 6 durable UI harness for the Academy interaction script.
 *
 * It runs the shipped `academy-tab.js` inside a minimal deterministic DOM so keyboard/focus,
 * double-submit, expansion disclosure, timezone conversion and clock behaviour are tested
 * without a browser dependency.
 */
(() => {
    'use strict';
    const fs = require('fs');
    const path = require('path');
    const vm = require('vm');

    const assert = (condition, message) => {
        if (!condition) throw new Error(message);
    };

    const fixedInstant = '2026-12-12T09:00:00.000Z';
    const fixedEpoch = Date.parse(fixedInstant);
    class FixedDate extends Date {
        constructor(...args) {
            if (args.length === 0) super(fixedEpoch);
            else super(...args);
        }
        static now() {
            return fixedEpoch;
        }
    }

    const attrs = (initial = {}) => new Map(Object.entries(initial));
    const makeElement = (initialAttrs = {}) => {
        const store = attrs(initialAttrs);
        const listeners = new Map();
        const classes = new Set();
        const element = {
            store,
            listeners,
            dataset: {},
            classList: {
                add(name) { classes.add(name); },
                remove(name) { classes.delete(name); },
                contains(name) { return classes.has(name); },
            },
            textContent: '',
            value: '',
            disabled: false,
            focused: false,
            modal: false,
            showModalCalls: 0,
            closeCalls: 0,
            focusCalls: 0,
            getAttribute(name) { return store.has(name) ? store.get(name) : null; },
            setAttribute(name, value) { store.set(String(name), String(value)); },
            removeAttribute(name) { store.delete(String(name)); },
            hasAttribute(name) { return store.has(String(name)); },
            addEventListener(type, callback) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(callback);
            },
            dispatch(type, event) {
                for (const callback of (listeners.get(type) || [])) callback(event);
            },
            focus() { element.focused = true; element.focusCalls += 1; },
            select() { element.selected = true; },
            showModal() { element.modal = true; element.showModalCalls += 1; },
            close() { element.modal = false; element.closeCalls += 1; },
            querySelectorAll() { return []; },
            querySelector() { return null; },
            closest() { return null; },
        };
        return element;
    };

    const makeDialog = (fields = {}) => {
        const dialog = makeElement();
        const hidden = {};
        for (const [name, value] of Object.entries(fields)) {
            const input = makeElement({ name, type: 'hidden', value: String(value) });
            input.value = String(value);
            hidden[`input[name="${name}"]`] = input;
        }
        const target = makeElement();
        const firstInput = makeElement({ name: 'first_field' });
        const buttons = [];
        const messageArea = makeElement();
        const extra = {};
        dialog.querySelector = (selector) => {
            if (hidden[selector]) return hidden[selector];
            if (selector === '[data-dzn-academy-target]') return target;
            if (selector === 'input:not([type="hidden"]), select') return firstInput;
            if (selector === '[data-dzn-academy-message-text]') return messageArea;
            if (extra[selector]) return extra[selector];
            return null;
        };
        dialog.querySelectorAll = (selector) => selector === 'button[type="submit"]' ? buttons : [];
        dialog.hidden = hidden;
        dialog.target = target;
        dialog.firstInput = firstInput;
        dialog.buttons = buttons;
        dialog.messageArea = messageArea;
        dialog.extra = extra;
        return dialog;
    };

    const makeClosable = (fieldMap, classSelector = '') => {
        const element = makeElement();
        element.closest = (selector) => {
            if (fieldMap[selector]) return fieldMap[selector];
            if (classSelector && selector === classSelector) return element;
            return null;
        };
        return element;
    };

    // Build the tiny document the shipped script interacts with.
    const clockDateAcademy = makeElement();
    const clockTimeAcademy = makeElement();
    const clockDateTeacher = makeElement();
    const clockTimeTeacher = makeElement();
    const makeClock = (zone, dateEl, timeEl) => {
        const clock = makeElement({ 'data-zone': zone, 'data-dzn-academy-clock': zone });
        clock.querySelector = (selector) => {
            if (selector === '[data-dzn-clock-date]') return dateEl;
            if (selector === '[data-dzn-clock-time]') return timeEl;
            return null;
        };
        return clock;
    };
    const clocks = [
        makeClock('Australia/Brisbane', clockDateAcademy, clockTimeAcademy),
        makeClock('Asia/Tehran', clockDateTeacher, clockTimeTeacher),
        makeClock('Not/AZone', makeElement(), makeElement()),
    ];

    const createDialog = makeDialog({
        action: 'dzn_academy_row_action',
        operation: 'create_intro',
        idempotency_key: 'old-key',
        request_id: '',
        confirmation_id: '',
        confirmation_version: '',
        class_id: '',
        schedule_version_id: '',
        assignment_id: '',
    });
    createDialog.extra['input[name="evidence_at"]'] = makeElement();
    const closeButton = makeElement();
    closeButton.closest = (selector) => selector === 'dialog' ? createDialog : (selector === '[data-dzn-academy-close]' ? closeButton : null);

    const whatsappDialog = makeDialog({ request_id: '' });
    const whatsappTemplate = makeElement();
    whatsappTemplate.content = { textContent: 'Hello {{name}} / {{teacher}} / {{course}} / {{portal_url}}' };
    const whatsappLink = makeElement({ 'data-dzn-academy-whatsapp-link': '', href: '#' });
    whatsappDialog.extra['[data-dzn-academy-whatsapp-link]'] = whatsappLink;
    whatsappDialog.extra['[data-dzn-academy-whatsapp-target]'] = makeElement();

    const copyButton = makeElement();
    copyButton.textContent = 'Copy message';
    copyButton.closest = (selector) => selector === 'dialog' ? whatsappDialog : (selector === '[data-dzn-academy-copy]' ? copyButton : null);

    const blockedLink = makeElement({ 'data-dzn-academy-whatsapp-link': '', 'aria-disabled': 'true' });
    blockedLink.closest = (selector) => selector === '[data-dzn-academy-whatsapp-link][aria-disabled="true"]' ? blockedLink : null;

    const toggleButton = makeElement({ 'data-dzn-academy-toggle': 'enrolment-panel', 'aria-expanded': 'false' });
    const togglePanel = makeElement({ hidden: '' });
    togglePanel.removeAttribute('hidden');
    togglePanel.setAttribute('hidden', '');
    toggleButton.closest = (selector) => selector === '[data-dzn-academy-toggle]' ? toggleButton : null;

    const academyRoot = makeElement();
    const academyDetails = makeElement({ id: 'dzn-academy-open-detail' });
    academyDetails.setAttribute('open', '');
    academyDetails.open = true;
    const inlineForm = makeElement();
    inlineForm.closest = (selector) => (selector === 'form' || selector === '.dzn-academy') ? inlineForm : null;

    const timezoneField = makeElement({ name: 'schedule_timezone' });
    timezoneField.value = 'Australia/Brisbane';
    const dateField = makeElement({ name: 'local_wall_date' });
    dateField.value = '2026-12-13';
    const timeField = makeElement({ name: 'local_wall_time' });
    timeField.value = '04:00';
    const classDialog = makeElement();
    classDialog.querySelector = (selector) => {
        if (selector === 'input[name="schedule_timezone"]') return timezoneField;
        if (selector === 'input[name="local_wall_date"]') return dateField;
        if (selector === 'input[name="local_wall_time"]') return timeField;
        return null;
    };
    const enrolmentSelect = makeElement({ 'data-dzn-academy-class-enrolment': '' });
    enrolmentSelect.options = [
        { getAttribute: (name) => name === 'data-timezone' ? 'Asia/Tehran' : null },
        { getAttribute: (name) => name === 'data-timezone' ? 'America/New_York' : null },
    ];
    enrolmentSelect.selectedIndex = 0;
    enrolmentSelect.closest = (selector) => selector === 'dialog' ? classDialog : (selector === '[data-dzn-academy-class-enrolment]' ? enrolmentSelect : null);

    const submitForm = makeElement();
    const submitButton = makeElement({ type: 'submit' });
    submitButton.textContent = 'Create introduction';
    submitForm.buttons = [submitButton];
    submitForm.querySelectorAll = (selector) => selector === 'button[type="submit"]' ? submitForm.buttons : [];
    submitForm.closest = (selector) => selector === 'dialog.dzn-academy-dialog form' ? submitForm : null;

    const attendanceDialog = makeDialog({
        class_id: '',
        schedule_version_id: '',
    });
    const attendanceSelect = makeElement({ name: 'attendance_status' });
    attendanceSelect.value = '';
    attendanceSelect.options = [
        { value: 'delivered' },
        { value: 'student_no_show' },
        { value: 'review_required' },
    ];
    attendanceDialog.extra['select[name="attendance_status"]'] = attendanceSelect;
    attendanceDialog.extra['[data-dzn-academy-current-attendance]'] = makeElement();

    const dialogs = [createDialog, whatsappDialog, attendanceDialog];
    const documentListeners = new Map();
    let clipboardText = '';
    const timeoutQueue = [];
    const intervalCalls = [];
    const windowListeners = new Map();

    const document = {
        hidden: false,
        addEventListener(type, callback) {
            if (!documentListeners.has(type)) documentListeners.set(type, []);
            documentListeners.get(type).push(callback);
        },
        querySelector(selector) {
            if (selector === '.dzn-academy') return academyRoot;
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '[data-dzn-academy-clock]') return clocks;
            if (selector === 'dialog.dzn-academy-dialog') return dialogs;
            if (selector === 'dialog.dzn-academy-dialog form[data-dzn-academy-submitting]') {
                return submitForm.hasAttribute('data-dzn-academy-submitting') ? [submitForm] : [];
            }
            if (selector === '.dzn-academy details') return [academyDetails];
            if (selector === '[data-dzn-academy-toggle]') return [toggleButton];
            if (selector === '[data-dzn-academy-toggle][aria-expanded="true"]') {
                return toggleButton.getAttribute('aria-expanded') === 'true' ? [toggleButton] : [];
            }
            return [];
        },
        getElementById(id) {
            if (id === 'dzn-academy-create') return createDialog;
            if (id === 'dzn-academy-whatsapp') return whatsappDialog;
            if (id === 'dzn-academy-class-attendance') return attendanceDialog;
            if (id === 'enrolment-panel') return togglePanel;
            if (id === 'dzn-academy-whatsapp-template') return whatsappTemplate;
            return null;
        },
    };
    const dispatchDocument = (type, event) => {
        for (const callback of (documentListeners.get(type) || [])) callback(event);
    };

    const sessionStore = new Map();
    const sessionStorage = {
        getItem(key) { return sessionStore.has(key) ? sessionStore.get(key) : null; },
        setItem(key, value) { sessionStore.set(String(key), String(value)); },
        removeItem(key) { sessionStore.delete(key); },
    };
    let lastScroll = null;
    const window = {
        crypto: { randomUUID: () => '11111111-1111-4111-8111-111111111111' },
        location: { search: '?page=dzn-academy', pathname: '/wp-admin/admin.php' },
        sessionStorage,
        scrollY: 640,
        scrollTo(...args) {
            lastScroll = args.length > 1 ? Number(args[1]) : Number(args[0] && args[0].top);
        },
        requestAnimationFrame(callback) { callback(); return 1; },
        setTimeout(callback) { timeoutQueue.push(callback); return timeoutQueue.length; },
        setInterval(callback, delay) { intervalCalls.push({ callback, delay }); return intervalCalls.length; },
        addEventListener(type, callback) {
            if (!windowListeners.has(type)) windowListeners.set(type, []);
            windowListeners.get(type).push(callback);
        },
    };
    const flushTimeouts = () => {
        while (timeoutQueue.length) timeoutQueue.shift()();
    };

    const navigator = {
        clipboard: {
            writeText(value) {
                clipboardText = String(value);
                return {
                    then(callback) {
                        callback();
                        return { catch() {} };
                    },
                };
            },
        },
    };

    const source = fs.readFileSync(path.resolve(__dirname, '../src/Admin/Assets/academy-tab.js'), 'utf8');
    const sandbox = {
        window,
        document,
        navigator,
        Date: FixedDate,
        module: { exports: {} },
        console,
    };
    vm.runInNewContext(source, sandbox, { filename: 'academy-tab.js' });

    // 1. Live clocks tick from IANA zones and never throw on an invalid zone.
    assert(clockTimeAcademy.textContent === '19:00:00', 'Brisbane clock must render the fixed instant in Australia/Brisbane');
    assert(clockTimeTeacher.textContent === '12:30:00', 'Teacher clock must render the fixed instant in Asia/Tehran');
    assert(clockDateAcademy.textContent.includes('2026'), 'Clock date must be rendered');
    assert(clocks[0].getAttribute('datetime') === fixedInstant, 'Clock must expose the ISO datetime value');
    assert(intervalCalls.length === 1 && intervalCalls[0].delay === 1000, 'Clocks must tick every second');

    // 2. Opening a dialog uses showModal, populates hidden context and focuses the first field.
    const createOpener = makeElement({
        'data-dzn-academy-open': 'create',
        'data-request-id': '42',
        'data-student': 'Synthetic Student',
    });
    createOpener.closest = (selector) => selector === '[data-dzn-academy-open]' ? createOpener : null;
    dispatchDocument('click', { target: createOpener, preventDefault() { throw new Error('unexpected preventDefault'); } });
    assert(createDialog.showModalCalls === 1 && createDialog.modal === true, 'A dialog opener must call showModal()');
    assert(createDialog.hidden['input[name="request_id"]'].value === '42', 'Dialog hidden request context must be filled');
    assert(createDialog.hidden['input[name="idempotency_key"]'].value === '11111111-1111-4111-8111-111111111111', 'A new dialog submission must receive a fresh idempotency key');
    assert(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(createDialog.extra['input[name="evidence_at"]'].value), 'A new dialog must carry a stable UTC evidence instant');
    assert(createDialog.target.textContent.includes('Create an introduction'), 'Dialog target copy must be filled');
    flushTimeouts();
    assert(createDialog.firstInput.focused === true, 'Opening a dialog must focus its first visible input');
    dispatchDocument('click', { target: closeButton, preventDefault() {} });
    assert(createDialog.closeCalls === 1 && createDialog.modal === false, 'The close control must close the dialog');
    createDialog.modal = true;
    createDialog.dispatch('click', { target: createDialog });
    assert(createDialog.closeCalls === 2 && createDialog.modal === false, 'Clicking the dialog backdrop must close the dialog');

    // 3. Double-submit protection disables the submit control once and resets on pageshow.
    const firstSubmit = { target: submitForm, prevented: false, preventDefault() { this.prevented = true; } };
    dispatchDocument('submit', firstSubmit);
    assert(firstSubmit.prevented === false, 'The first submit must proceed');
    assert(submitForm.getAttribute('data-dzn-academy-submitting') === '1', 'The form must be marked as submitting');
    assert(submitButton.disabled === true && submitButton.textContent === 'Working…', 'The first submit must disable the button');
    const secondSubmit = { target: submitForm, prevented: false, preventDefault() { this.prevented = true; } };
    dispatchDocument('submit', secondSubmit);
    assert(secondSubmit.prevented === true, 'A duplicate submit must be prevented');
    for (const callback of (windowListeners.get('pageshow') || [])) callback();
    assert(submitForm.hasAttribute('data-dzn-academy-submitting') === false, 'pageshow must reset the submitting state');
    assert(submitButton.disabled === false && submitButton.textContent === 'Create introduction', 'pageshow must restore the submit button');

    // 4. The enrolment disclosure toggles hidden and aria-expanded together.
    dispatchDocument('click', { target: toggleButton, preventDefault() {} });
    assert(togglePanel.hasAttribute('hidden') === false && toggleButton.getAttribute('aria-expanded') === 'true', 'Opening the class list must reveal it and update aria-expanded');
    dispatchDocument('click', { target: toggleButton, preventDefault() {} });
    assert(togglePanel.hasAttribute('hidden') === true && toggleButton.getAttribute('aria-expanded') === 'false', 'Closing the class list must hide it and update aria-expanded');

    // 5. Switching the service timezone preserves the instant; a DST gap clears the fields.
    dispatchDocument('change', { target: enrolmentSelect });
    assert(timezoneField.value === 'Asia/Tehran', 'The selected timezone must update the schedule field');
    assert(dateField.value === '2026-12-12' && timeField.value === '21:30', 'Timezone switch must preserve the instant across midnight');
    timezoneField.value = 'America/New_York';
    dateField.value = '2026-03-08';
    timeField.value = '02:30';
    enrolmentSelect.selectedIndex = 0;
    enrolmentSelect.options[0] = { getAttribute: (name) => name === 'data-timezone' ? 'Australia/Brisbane' : null };
    dispatchDocument('change', { target: enrolmentSelect });
    assert(dateField.value === '' && timeField.value === '', 'A DST gap source wall clock must clear the date and time');
    assert(timezoneField.value === 'Australia/Brisbane', 'The timezone field must still update after clearing the invalid wall clock');

    // 6. WhatsApp composition, copy and disabled-link behaviour never claim a send.
    const whatsappOpener = makeElement({
        'data-dzn-academy-open': 'whatsapp',
        'data-request-id': '7',
        'data-student': 'Sara',
        'data-teacher': 'Nima',
        'data-course': 'Setar',
        'data-phone': '+61 400 000 000',
        'data-portal': 'https://example.test/student-portal/',
    });
    whatsappOpener.closest = (selector) => selector === '[data-dzn-academy-open]' ? whatsappOpener : null;
    dispatchDocument('click', { target: whatsappOpener, preventDefault() {} });
    assert(whatsappDialog.modal === true, 'Send message must open in the in-page dialog');
    assert(whatsappDialog.messageArea.value === 'Hello Sara / Nima / Setar / https://example.test/student-portal/', 'Composed message must substitute all reviewed placeholders');
    assert(whatsappLink.href === 'https://wa.me/61400000000?text=' + encodeURIComponent(whatsappDialog.messageArea.value), 'WhatsApp link must prefill the reviewed message');
    assert(whatsappLink.getAttribute('aria-disabled') === null, 'A recorded mobile number must enable the WhatsApp link');
    dispatchDocument('click', { target: copyButton, preventDefault() {} });
    assert(clipboardText === whatsappDialog.messageArea.value, 'Copy must place the composed message on the clipboard');
    assert(copyButton.textContent === 'Copied', 'Copy must confirm without claiming a send');
    const blocked = { target: blockedLink, prevented: false, preventDefault() { this.prevented = true; } };
    dispatchDocument('click', blocked);
    assert(blocked.prevented === true, 'A WhatsApp link without a mobile number must be blocked');

    // 6b. The attendance selector always resets on open, preserving only an explicit Absent preset.
    const absentOpener = makeElement({
        'data-dzn-academy-open': 'class-attendance',
        'data-class-id': '55',
        'data-schedule-version-id': '77',
        'data-class-label': 'class 5',
        'data-attendance-status': 'Awaiting outcome',
        'data-default-attendance-status': 'student_no_show',
    });
    absentOpener.closest = (selector) => selector === '[data-dzn-academy-open]' ? absentOpener : null;
    dispatchDocument('click', { target: absentOpener, preventDefault() {} });
    assert(attendanceDialog.modal === true && attendanceSelect.value === 'student_no_show', 'The Absent action must preset the attendance selector to student_no_show');
    assert(attendanceDialog.extra['[data-dzn-academy-current-attendance]'].textContent === 'Awaiting outcome', 'The dialog must display the current canonical status');
    const changeOpener = makeElement({
        'data-dzn-academy-open': 'class-attendance',
        'data-class-id': '56',
        'data-schedule-version-id': '78',
        'data-class-label': 'class 6',
        'data-attendance-status': 'Review required',
    });
    changeOpener.closest = (selector) => selector === '[data-dzn-academy-open]' ? changeOpener : null;
    dispatchDocument('click', { target: changeOpener, preventDefault() {} });
    assert(attendanceSelect.value === 'delivered', 'Opening Change attendance after Absent must reset the selector to the first canonical status');
    assert(attendanceDialog.hidden['input[name="class_id"]'].value === '56', 'The attendance dialog must fill the selected class context');

    // 7. Applying an action preserves the open disclosure, open class list and scroll position.
    dispatchDocument('click', { target: toggleButton, preventDefault() {} });
    dispatchDocument('submit', { target: inlineForm, preventDefault() {} });
    const saved = JSON.parse(sessionStorage.getItem('dzn-academy:ui-state'));
    assert(saved.scrollY === 640, 'Submitting an Academy form must remember the scroll position');
    assert(saved.details.some((entry) => entry.id === 'dzn-academy-open-detail'), 'Submitting must remember open details');
    assert(saved.panels.includes('enrolment-panel'), 'Submitting must remember open class lists');

    toggleButton.setAttribute('aria-expanded', 'false');
    togglePanel.setAttribute('hidden', '');
    academyDetails.removeAttribute('open');
    academyDetails.open = false;
    lastScroll = null;
    vm.runInNewContext(source, sandbox, { filename: 'academy-tab.js' });
    assert(academyDetails.hasAttribute('open') && academyDetails.open === true, 'Reload must reopen the same detail');
    assert(toggleButton.getAttribute('aria-expanded') === 'true' && togglePanel.hasAttribute('hidden') === false, 'Reload must reopen the same class list');
    assert(lastScroll === 640, 'Reload must restore the saved scroll position');
    assert(sessionStorage.getItem('dzn-academy:ui-state') === null, 'Restored UI state must be cleared so stale scrolling never repeats');

    console.log('Academy dashboard Phase 6 UI unit passed');
})();
