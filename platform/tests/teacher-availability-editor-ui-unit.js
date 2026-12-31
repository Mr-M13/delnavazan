/**
 * Deterministic DOM harness for the Teacher availability editor.
 *
 * Runs the shipped `theme/assets/js/availability-planner.js` against a minimal
 * DOM and verifies independent period rows, empty new rows, no start/end
 * synchronisation, adding/removing without touching other periods, save-time
 * validation that preserves values, HH:MM serialization and day switching.
 */
(() => {
    'use strict';
    const fs = require('fs');
    const path = require('path');
    const vm = require('vm');

    const assert = (condition, message) => {
        if (!condition) throw new Error(message);
    };

    const attrMap = (initial = {}) => new Map(Object.entries(initial).map(([key, value]) => [String(key), String(value)]));

    class Element {
        constructor(tagName, attrs = {}) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = attrMap(attrs);
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = String(attrs.class || '');
            this.value = attrs.value === undefined ? '' : String(attrs.value);
            this._textContent = '';
            this.type = attrs.type || '';
            this.hidden = Object.prototype.hasOwnProperty.call(attrs, 'hidden');
            this.focused = false;
            this.classList = {
                _set: () => new Set(this.className.split(/\s+/).filter(Boolean)),
                add: (name) => { const set = this.classList._set(); set.add(name); this.className = [...set].join(' '); },
                remove: (name) => { const set = this.classList._set(); set.delete(name); this.className = [...set].join(' '); },
                toggle: (name, force) => {
                    const set = this.classList._set();
                    const enable = force === undefined ? !set.has(name) : !!force;
                    if (enable) set.add(name); else set.delete(name);
                    this.className = [...set].join(' ');
                    return enable;
                },
                contains: (name) => this.classList._set().has(name),
            };
        }
        get textContent() { return this._textContent; }
        set textContent(value) { this._textContent = String(value === null || value === undefined ? '' : value); }
        getAttribute(name) { return this.attrs.has(String(name)) ? this.attrs.get(String(name)) : null; }
        setAttribute(name, value) {
            const key = String(name);
            const stringValue = String(value);
            this.attrs.set(key, stringValue);
            if (key === 'class') this.className = stringValue;
            if (key === 'value') this.value = stringValue;
        }
        removeAttribute(name) { this.attrs.delete(String(name)); }
        hasAttribute(name) { return this.attrs.has(String(name)); }
        addEventListener(type, callback) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(callback);
        }
        dispatch(type, event) {
            for (const callback of (this.listeners.get(type) || [])) callback(event || {});
        }
        append(...nodes) {
            for (const node of nodes) {
                if (node && typeof node === 'object') {
                    node.parentNode = this;
                    this.children.push(node);
                }
            }
        }
        appendChild(node) { this.append(node); return node; }
        replaceChildren(...nodes) { this.children = []; this.append(...nodes); }
        focus() { this.focused = true; }
        closest(selector) {
            let current = this;
            while (current) {
                if (current.matches && current.matches(selector)) return current;
                current = current.parentNode;
            }
            return null;
        }
        matches(selector) {
            return selector.split(',').some((part) => {
                const token = part.trim();
                if (!token) return false;
                if (token.startsWith('.')) return this.classList.contains(token.slice(1));
                const attr = token.match(/^\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]$/);
                if (attr) return attr[2] === undefined ? this.hasAttribute(attr[1]) : this.getAttribute(attr[1]) === attr[2];
                return false;
            });
        }
        querySelectorAll(selector) {
            const found = [];
            const walk = (node) => {
                for (const child of node.children || []) {
                    if (child.matches && child.matches(selector)) found.push(child);
                    walk(child);
                }
            };
            walk(this);
            return found;
        }
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    }

    const makeRoot = (payload) => {
        const root = new Element('section', { 'data-dzn-planner-root': '' });
        const dataNode = new Element('script', { 'data-dzn-planner-data': '' });
        dataNode.textContent = JSON.stringify(payload);
        const ranges = new Element('div', { 'data-dzn-ap-ranges': '' });
        const dayTitle = new Element('h3', { 'data-dzn-ap-day-title': '' });
        const status = new Element('p', { 'data-dzn-ap-status': '' });
        const unsaved = new Element('span', { 'data-dzn-ap-unsaved': '', hidden: '' });
        const form = new Element('form', { 'data-dzn-ap-form': '' });
        const rangesField = new Element('input', { type: 'hidden', 'data-dzn-ap-ranges-field': '', value: '[]' });
        const readyField = new Element('input', { type: 'hidden', 'data-dzn-ap-ready-field': '', value: '0' });
        const instrumentField = new Element('input', { type: 'hidden', 'data-dzn-ap-instrument-field': '', value: '' });
        const emptyInstrumentField = new Element('input', { type: 'hidden', 'data-dzn-ap-empty-instrument-field': '', value: '' });
        const copyInstrumentField = new Element('input', { type: 'hidden', 'data-dzn-ap-copy-instrument-field': '', value: '' });
        const emptyForm = new Element('form', { 'data-dzn-ap-empty-form': '' });
        const copyForm = new Element('form', { 'data-dzn-ap-copy-form': '' });
        const add = new Element('button', { 'data-dzn-ap-add': '', type: 'button' });
        const clear = new Element('button', { 'data-dzn-ap-clear-day': '', type: 'button' });
        const goldenNote = new Element('p', { 'data-dzn-ap-golden-note': '' });
        const metrics = {
            allocated: new Element('strong', { 'data-dzn-ap-metric': 'allocated' }),
            available: new Element('strong', { 'data-dzn-ap-metric': 'available' }),
            golden: new Element('strong', { 'data-dzn-ap-metric': 'golden' }),
            intake: new Element('bdi', { 'data-dzn-ap-intake': '' }),
        };
        const days = {};
        const instruments = {};
        const dayButtons = [];
        const instrumentButtons = [];
        for (const day of [1, 2, 3, 4, 5, 6, 7]) {
            const button = new Element('button', { 'data-dzn-ap-day': String(day), type: 'button' });
            const total = new Element('small', { 'data-dzn-ap-day-total': String(day) });
            button.append(total);
            total.closest = (selector) => selector === '[data-dzn-ap-day]' ? button : null;
            days[day] = { button, total };
            dayButtons.push(button);
        }
        for (const id of Object.keys(payload.instruments)) {
            const button = new Element('button', { 'data-dzn-ap-instrument': String(id), type: 'button' });
            instruments[id] = button;
            instrumentButtons.push(button);
        }
        root.append(dataNode, ranges, dayTitle, status, unsaved, form, rangesField, readyField, instrumentField, emptyInstrumentField, copyInstrumentField, emptyForm, copyForm, add, clear, goldenNote, metrics.allocated, metrics.available, metrics.golden, metrics.intake);
        root.querySelector = (selector) => {
            const direct = {
                '[data-dzn-planner-data]': dataNode,
                '[data-dzn-ap-ranges]': ranges,
                '[data-dzn-ap-day-title]': dayTitle,
                '[data-dzn-ap-status]': status,
                '[data-dzn-ap-unsaved]': unsaved,
                '[data-dzn-ap-form]': form,
                '[data-dzn-ap-ranges-field]': rangesField,
                '[data-dzn-ap-ready-field]': readyField,
                '[data-dzn-ap-instrument-field]': instrumentField,
                '[data-dzn-ap-empty-instrument-field]': emptyInstrumentField,
                '[data-dzn-ap-copy-instrument-field]': copyInstrumentField,
                '[data-dzn-ap-empty-form]': emptyForm,
                '[data-dzn-ap-copy-form]': copyForm,
                '[data-dzn-ap-add]': add,
                '[data-dzn-ap-clear-day]': clear,
                '[data-dzn-ap-golden-note]': goldenNote,
                '[data-dzn-ap-metric="allocated"]': metrics.allocated,
                '[data-dzn-ap-metric="available"]': metrics.available,
                '[data-dzn-ap-metric="golden"]': metrics.golden,
                '[data-dzn-ap-intake]': metrics.intake,
            };
            if (direct[selector]) return direct[selector];
            const dayTotal = selector.match(/^\[data-dzn-ap-day-total="(\d+)"\]$/);
            if (dayTotal) return days[Number(dayTotal[1])]?.total || null;
            return root.querySelectorAll(selector)[0] || null;
        };
        root.querySelectorAll = (selector) => {
            if (selector === '[data-dzn-ap-day]') return dayButtons;
            if (selector === '[data-dzn-ap-instrument]') return instrumentButtons;
            return Element.prototype.querySelectorAll.call(root, selector);
        };
        return { root, ranges, status, unsaved, form, rangesField, readyField, instrumentField, emptyInstrumentField, copyInstrumentField, emptyForm, copyForm, add, clear, days, instruments };
    };

    const payload = {
        instruments: {
            1: { id: 1, name: 'Setar', status: 'explicit', days: {
                1: [],
                2: [],
                3: [],
                4: [],
                5: [],
                6: [{ start: '09:00', end: '10:00' }, { start: '10:00', end: '11:00' }],
                7: [{ start: '07:00', end: '08:00', state: 'requestable' }],
            } },
            2: { id: 2, name: 'Tar', status: 'inherit', days: {
                1: [], 2: [], 3: [], 4: [], 5: [], 6: [], 7: [],
            } },
        },
        labels: { days: { 1: 'دوشنبه', 2: 'سه‌شنبه', 3: 'چهارشنبه', 4: 'پنجشنبه', 5: 'جمعه', 6: 'شنبه', 7: 'یکشنبه' } },
        golden: { 6: [{ start: '09:00', end: '11:00' }] },
        selected: 1,
        timezone: 'Asia/Tehran',
        intake: 0,
        golden_policy_timezone: 'Asia/Tehran',
        golden_configured: true,
    };

    const dom = makeRoot(payload);
    const document = {
        querySelectorAll(selector) { return selector === '[data-dzn-planner-root]' ? [dom.root] : []; },
        createElement(tagName) { return new Element(tagName); },
    };
    const windowEvents = new Map();
    let confirmAnswer = true;
    let confirmCalls = 0;
    const window = {
        confirm: () => { confirmCalls += 1; return confirmAnswer; },
        addEventListener(type, callback) {
            if (!windowEvents.has(type)) windowEvents.set(type, []);
            windowEvents.get(type).push(callback);
        },
    };
    const source = fs.readFileSync(path.join(__dirname, '../../theme/assets/js/availability-planner.js'), 'utf8');
    vm.runInNewContext(source, { document, window, console, String, Number, Object, Array, Math, JSON, Error }, { filename: 'availability-planner.js' });

    const rows = () => dom.ranges.querySelectorAll('.dzn-ap__range');
    const inputs = (rowNode) => rowNode.querySelectorAll('[data-dzn-ap-time]');
    const setValue = (input, value) => { input.value = value; input.dispatch('input'); };
    const submit = () => {
        const event = { prevented: false, preventDefault() { this.prevented = true; } };
        dom.form.dispatch('submit', event);
        return event;
    };

    // Saved adjacent periods stay separate and use direct HH:MM text fields.
    assert(rows().length === 2, 'Two saved periods must render as two independent rows');
    assert(inputs(rows()[0])[0].value === '09:00' && inputs(rows()[0])[1].value === '10:00', 'First saved period must load unchanged');
    assert(inputs(rows()[1])[0].value === '10:00' && inputs(rows()[1])[1].value === '11:00', 'Adjacent saved period must not be merged on load');
    assert(inputs(rows()[0]).every((input) => input.type === 'text'), 'Time controls must be text HH:MM inputs, not a clock/time picker');
    assert(dom.days[6].button.classList.contains('is-active'), 'The initial day must be selected');
    assert(dom.readyField.value === '1', 'Initialization must set planner_ready only after setup completes');
    const beforeUnload = () => {
        const event = { prevented: false, preventDefault() { this.prevented = true; }, returnValue: '' };
        for (const callback of (windowEvents.get('beforeunload') || [])) callback(event);
        return event;
    };
    assert(beforeUnload().prevented === false, 'A pristine editor must not block navigation');

    // Adding a period starts empty, focuses the new row, and leaves existing rows untouched.
    dom.add.dispatch('click');
    assert(rows().length === 3, 'Adding a period must append one row');
    assert(inputs(rows()[0])[0].value === '09:00' && inputs(rows()[0])[1].value === '10:00', 'Adding a period must not change the first period');
    assert(inputs(rows()[1])[0].value === '10:00' && inputs(rows()[1])[1].value === '11:00', 'Adding a period must not change the second period');
    assert(inputs(rows()[2])[0].value === '' && inputs(rows()[2])[1].value === '', 'A new period must start with empty start and end fields');
    assert(inputs(rows()[2])[0].focused, 'The new period start field must receive focus');

    // Editing start does not auto-fill or modify end, and leaves other rows unchanged.
    setValue(inputs(rows()[2])[0], '12:30');
    assert(inputs(rows()[2])[1].value === '', 'Changing start must not populate end automatically');
    assert(inputs(rows()[0])[0].value === '09:00' && inputs(rows()[1])[1].value === '11:00', 'Editing one row must not touch other rows');
    setValue(inputs(rows()[2])[1], '14:00');
    assert(inputs(rows()[2])[0].value === '12:30', 'Changing end must not touch start');

    // Removing a middle row preserves stable IDs/values of the remaining rows.
    const removeButton = rows()[1].querySelector('.dzn-ap__remove');
    removeButton.dispatch('click', {});
    assert(rows().length === 2, 'Removing a period must remove only that row');
    assert(inputs(rows()[0])[0].value === '09:00' && inputs(rows()[0])[1].value === '10:00', 'Removing a period must preserve the first period');
    assert(inputs(rows()[1])[0].value === '12:30' && inputs(rows()[1])[1].value === '14:00', 'Removing a period must preserve the added period');

    // Incomplete range validation blocks save, shows a specific message and preserves values.
    setValue(inputs(rows()[1])[1], '');
    const incomplete = submit();
    assert(incomplete.prevented === true, 'Saving an incomplete range must be prevented');
    assert(dom.status.textContent.includes('کامل وارد کنید'), 'Incomplete range validation must show a specific message');
    assert(inputs(rows()[1])[0].value === '12:30' && inputs(rows()[1])[1].value === '', 'Validation failure must preserve entered values');

    // Invalid and overlapping ranges are handled on save without clearing values.
    setValue(inputs(rows()[1])[1], '11:00');
    const reversed = submit();
    assert(reversed.prevented === true && dom.status.textContent.includes('بعد از ساعت شروع'), 'End before start must be refused on save');
    assert(inputs(rows()[1])[0].value === '12:30' && inputs(rows()[1])[1].value === '11:00', 'Reversed range values must be preserved');
    setValue(inputs(rows()[1])[0], '09:30');
    setValue(inputs(rows()[1])[1], '10:30');
    const overlap = submit();
    assert(overlap.prevented === true && dom.status.textContent.includes('هم‌پوشانی'), 'Overlapping same-day periods must be refused on save');
    assert(inputs(rows()[1])[0].value === '09:30' && inputs(rows()[1])[1].value === '10:30', 'Overlapping values must be preserved');
    setValue(inputs(rows()[1])[0], '12:00');
    setValue(inputs(rows()[1])[1], '24:00');
    const nonQuarter = submit();
    assert(nonQuarter.prevented === false, 'Aligned 15-minute ranges including 24:00 end must be valid');
    const serialized = JSON.parse(dom.rangesField.value);
    const serializedDay6 = serialized.filter((range) => range.weekday === 6);
    const serializedDay7 = serialized.filter((range) => range.weekday === 7);
    assert(serialized.length === 3 && serializedDay6.length === 2, 'Saving must serialize each period independently, including untouched days');
    assert(serializedDay6[0].weekday === 6 && serializedDay6[0].start === '09:00' && serializedDay6[0].end === '10:00', 'First period serialization must be correct');
    assert(serializedDay6[1].weekday === 6 && serializedDay6[1].start === '12:00' && serializedDay6[1].end === '24:00', 'Second period serialization must be correct and preserve 24:00');
    assert(serializedDay7.length === 1 && serializedDay7[0].start === '07:00' && serializedDay7[0].state === 'requestable', 'Untouched requestable period must keep its state on serialization');

    // Switching days keeps independent rows and serializes both days.
    dom.days[1].button.dispatch('click', {});
    assert(rows().length === 0, 'An empty day must render no period rows');
    dom.add.dispatch('click');
    setValue(inputs(rows()[0])[0], '08:00');
    setValue(inputs(rows()[0])[1], '09:00');
    dom.days[6].button.dispatch('click', {});
    assert(rows().length === 2 && inputs(rows()[0])[0].value === '09:00' && inputs(rows()[1])[0].value === '12:00', 'Switching back must preserve the day own periods');
    const event = submit();
    assert(event.prevented === false, 'Valid multi-day ranges must submit');
    const all = JSON.parse(dom.rangesField.value);
    assert(all.length === 4 && all.filter((range) => range.weekday === 6).length === 2 && all.some((range) => range.weekday === 1 && range.start === '08:00' && range.end === '09:00'), 'Hidden payload must contain every active instrument day period');
    assert(all.some((range) => range.weekday === 7 && range.start === '07:00' && range.end === '08:00' && range.state === 'requestable'), 'Hidden payload must round-trip an untouched requestable period state');
    assert(all.filter((range) => range.weekday === 6).every((range) => range.state === 'preferred' || range.state === 'requestable'), 'Serialized periods must carry an explicit availability state');

    // Invalid input is not normalized or reset when saving.
    dom.days[1].button.dispatch('click', {});
    setValue(inputs(rows()[0])[0], '8:00');
    const malformed = submit();
    assert(malformed.prevented === true && dom.status.textContent.includes('HH:MM'), 'Malformed time must be refused with an HH:MM message');
    assert(inputs(rows()[0])[0].value === '8:00' && inputs(rows()[0])[1].value === '09:00', 'Malformed values must remain untouched');

    // Fix the malformed value; a valid active-day save marks only the active instrument clean.
    setValue(inputs(rows()[0])[0], '08:00');
    const repaired = submit();
    assert(repaired.prevented === false, 'Corrected ranges must submit');
    assert(beforeUnload().prevented === false, 'Saving the active instrument must clear its dirty state');

    // 15-minute alignment validation marks and focuses the offending field without clearing values.
    setValue(inputs(rows()[0])[0], '08:05');
    const quarter = submit();
    assert(quarter.prevented === true && dom.status.textContent.includes('مضرب ۱۵'), 'Non-15-minute times must be refused on save');
    assert(inputs(rows()[0])[0].value === '08:05' && inputs(rows()[0])[1].value === '09:00', 'Non-15-minute values must be preserved');
    assert(inputs(rows()[0])[0].getAttribute('aria-invalid') === 'true' && inputs(rows()[0])[0].focused, 'The invalid start field must be marked and focused');
    setValue(inputs(rows()[0])[0], '08:15');
    setValue(inputs(rows()[0])[1], '09:15');
    assert(submit().prevented === false, 'Aligned 15-minute values must submit');

    // An error on another day switches to that day before marking/focusing the row.
    dom.days[6].button.dispatch('click', {});
    dom.add.dispatch('click');
    setValue(inputs(rows()[2])[0], '9:00');
    setValue(inputs(rows()[2])[1], '10:00');
    dom.days[1].button.dispatch('click', {});
    const crossDay = submit();
    assert(crossDay.prevented === true && dom.status.textContent.includes('HH:MM'), 'A malformed row on another day must block save with a specific message');
    assert(dom.days[6].button.classList.contains('is-active'), 'Submit validation must switch to the day containing the invalid row');
    assert(inputs(rows()[2])[0].value === '9:00' && inputs(rows()[2])[1].value === '10:00', 'Cross-day invalid values must be preserved');
    assert(inputs(rows()[2])[0].getAttribute('aria-invalid') === 'true' && inputs(rows()[2])[0].focused, 'The cross-day invalid row must be marked and focused after switching');
    setValue(inputs(rows()[2])[0], '10:00');
    setValue(inputs(rows()[2])[1], '11:00');
    assert(submit().prevented === false, 'Corrected cross-day row must submit');

    // Multi-instrument editing retains each instrument's independent state; saving one instrument
    // with another instrument's unsaved edits requires explicit confirmation and never silently clears it.
    dom.instruments[2].dispatch('click', {});
    assert(rows().length === 0, 'The second instrument must load its own empty schedule');
    dom.add.dispatch('click');
    setValue(inputs(rows()[0])[0], '10:00');
    setValue(inputs(rows()[0])[1], '11:00');
    assert(beforeUnload().prevented === true, 'Unsaved edits on an instrument must guard navigation');
    dom.instruments[1].dispatch('click', {});
    assert(rows().length === 3 && rows().some((r) => inputs(r)[0].value === '10:00' && inputs(r)[1].value === '11:00'), 'Switching instruments must preserve the first instrument state');
    confirmAnswer = false;
    const blockedSave = submit();
    assert(blockedSave.prevented === true && confirmCalls === 1 && dom.status.textContent.includes('تغییرات'), 'Saving one instrument with another dirty instrument must require explicit confirmation');
    assert(dom.unsaved.hidden === false, 'Other instrument unsaved state must keep the unsaved indicator visible');
    dom.instruments[2].dispatch('click', {});
    assert(rows().length === 1 && inputs(rows()[0])[0].value === '10:00' && inputs(rows()[0])[1].value === '11:00', 'Cancelled save must preserve the other instrument edits');
    dom.instruments[1].dispatch('click', {});
    confirmAnswer = true;
    const confirmedSave = submit();
    assert(confirmedSave.prevented === false && confirmCalls === 2, 'Explicit confirmation must allow saving the active instrument');
    assert(dom.unsaved.hidden === true && beforeUnload().prevented === false, 'An explicitly confirmed save must clear dirty state and suppress the native beforeunload prompt');
    dom.instruments[2].dispatch('click', {});
    assert(rows().length === 1 && inputs(rows()[0])[0].value === '10:00', 'Second instrument edits must remain until explicitly saved');
    const savedSecond = submit();
    assert(savedSecond.prevented === false, 'Saving the only dirty instrument must proceed without another confirmation');
    assert(dom.unsaved.hidden === true, 'Saving must clear the unsaved indicator');

    // Copy and explicit-empty form confirmations must preserve dirty state/guard on cancel
    // and clear state only after an accepted explicit action.
    setValue(inputs(rows()[0])[0], '10:15');
    assert(dom.unsaved.hidden === false && beforeUnload().prevented === true, 'A fresh edit must re-arm the unsaved guard');
    confirmAnswer = false;
    const copyCancel = { prevented: false, preventDefault() { this.prevented = true; } };
    dom.copyForm.dispatch('submit', copyCancel);
    assert(copyCancel.prevented === true && dom.unsaved.hidden === false && beforeUnload().prevented === true, 'Cancelling copy must preserve unsaved state and navigation guard');
    confirmAnswer = true;
    const copyConfirm = { prevented: false, preventDefault() { this.prevented = true; } };
    dom.copyForm.dispatch('submit', copyConfirm);
    assert(copyConfirm.prevented === false && dom.unsaved.hidden === true && beforeUnload().prevented === false, 'Confirming copy must clear dirty state and suppress the native prompt');
    dom.add.dispatch('click');
    assert(dom.unsaved.hidden === false && beforeUnload().prevented === true, 'A new edit after copy must re-arm the guard');
    confirmAnswer = false;
    const emptyCancel = { prevented: false, preventDefault() { this.prevented = true; } };
    dom.emptyForm.dispatch('submit', emptyCancel);
    assert(emptyCancel.prevented === true && dom.unsaved.hidden === false && beforeUnload().prevented === true, 'Cancelling the explicit empty action must preserve unsaved state and guard');
    confirmAnswer = true;
    const emptyConfirm = { prevented: false, preventDefault() { this.prevented = true; } };
    dom.emptyForm.dispatch('submit', emptyConfirm);
    assert(emptyConfirm.prevented === false && dom.unsaved.hidden === true && beforeUnload().prevented === false, 'Confirming the explicit empty action must clear dirty state and suppress the native prompt');

    // An inherited instrument schedule carries the same requestable row state through save serialization.
    const inheritedPayload = {
        instruments: { 3: { id: 3, name: 'Inherited', status: 'inherit', days: {
            1: [], 2: [], 3: [], 4: [], 5: [], 6: [{ start: '07:00', end: '08:00', state: 'requestable' }], 7: [],
        } } },
        labels: { days: { 1: 'دوشنبه', 2: 'سه‌شنبه', 3: 'چهارشنبه', 4: 'پنجشنبه', 5: 'جمعه', 6: 'شنبه', 7: 'یکشنبه' } },
        selected: 3,
        timezone: 'UTC',
        intake: 0,
    };
    const inheritedDom = makeRoot(inheritedPayload);
    const inheritedDocument = {
        querySelectorAll(selector) { return selector === '[data-dzn-planner-root]' ? [inheritedDom.root] : []; },
        createElement(tagName) { return new Element(tagName); },
    };
    const inheritedWindow = { confirm: () => true, addEventListener() {} };
    vm.runInNewContext(source, { document: inheritedDocument, window: inheritedWindow, console, String, Number, Object, Array, Math, JSON, Error }, { filename: 'availability-planner.js' });
    const inheritedSubmit = { prevented: false, preventDefault() { this.prevented = true; } };
    inheritedDom.form.dispatch('submit', inheritedSubmit);
    assert(inheritedSubmit.prevented === false, 'Inherited instrument schedule must submit unchanged');
    const inheritedSerialized = JSON.parse(inheritedDom.rangesField.value);
    assert(inheritedSerialized.length === 1 && inheritedSerialized[0].weekday === 6 && inheritedSerialized[0].start === '07:00' && inheritedSerialized[0].end === '08:00' && inheritedSerialized[0].state === 'requestable', 'Inherited requestable period must keep its state on serialization');

    console.log('Teacher availability editor UI unit passed');
})();
