(() => {
    'use strict';

    const pad = (value) => String(value).padStart(2, '0');

    const zonedParts = (instant, zone) => {
        try {
            const parts = new Intl.DateTimeFormat('en-CA', {
                timeZone: zone,
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hourCycle: 'h23',
            }).formatToParts(instant);
            const get = (type) => Number(parts.find((part) => part.type === type)?.value || NaN);
            const value = {
                year: get('year'),
                month: get('month'),
                day: get('day'),
                hour: get('hour'),
                minute: get('minute'),
                second: get('second'),
            };
            if (Object.values(value).some((part) => !Number.isFinite(part))) return null;
            return value;
        } catch (error) {
            return null;
        }
    };

    /**
     * Preserve the proposed instant when the operator switches the service timezone.
     * A DST gap or an unusable zone returns null so the caller can clear the fields
     * instead of silently reinterpreting the wall clock. A repeated autumn wall clock
     * resolves consistently to its earliest (first) occurrence in the source zone.
     */
    const convertWallClock = (date, time, fromZone, toZone) => {
        if (!date || !time || !fromZone || !toZone) return null;
        const dateMatch = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(date));
        const timeMatch = /^(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(String(time));
        if (!dateMatch || !timeMatch) return null;
        const year = Number(dateMatch[1]);
        const month = Number(dateMatch[2]);
        const day = Number(dateMatch[3]);
        const hour = Number(timeMatch[1]);
        const minute = Number(timeMatch[2]);
        const second = Number(timeMatch[3] || 0);
        const desired = Date.UTC(year, month - 1, day, hour, minute, second);
        if (!Number.isFinite(desired)) return null;
        try {
            // Candidate zone offsets around the wall date cover both sides of a DST change.
            // Verify every candidate against the requested wall clock; a spring-forward gap
            // produces no match and fails closed, while a fold produces two matches and the
            // earliest stamp (the first occurrence) wins in every timezone.
            const offsets = new Set();
            for (const probe of [desired - 2 * 86400000, desired, desired + 2 * 86400000]) {
                const parts = zonedParts(new Date(probe), fromZone);
                if (!parts) return null;
                offsets.add(Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, parts.second) - probe);
            }
            const matches = [];
            for (const offset of offsets) {
                const candidate = desired - offset;
                if (!Number.isFinite(candidate)) continue;
                const local = zonedParts(new Date(candidate), fromZone);
                if (!local) return null;
                if (local.year === year && local.month === month && local.day === day
                    && local.hour === hour && local.minute === minute && local.second === second) {
                    matches.push(candidate);
                }
            }
            if (matches.length === 0) return null;
            matches.sort((a, b) => a - b);
            const target = zonedParts(new Date(matches[0]), toZone);
            if (!target) return null;
            return {
                date: `${target.year}-${pad(target.month)}-${pad(target.day)}`,
                time: `${pad(target.hour)}:${pad(target.minute)}`,
            };
        } catch (error) {
            return null;
        }
    };

    if (typeof module === 'object' && module.exports) module.exports = { convertWallClock };
    if (typeof document === 'undefined') return;

    const instantParts = (utc, zone) => {
        if (!utc) return null;
        const iso = utc.includes('T') ? utc : utc.replace(' ', 'T') + 'Z';
        const instant = new Date(iso);
        if (Number.isNaN(instant.getTime())) return null;
        try {
            const parts = new Intl.DateTimeFormat('en-CA', {
                timeZone: zone || 'UTC',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23',
            }).formatToParts(instant);
            const get = (type) => parts.find((part) => part.type === type)?.value || '';
            const year = get('year');
            const month = get('month');
            const day = get('day');
            const hour = get('hour');
            const minute = get('minute');
            if (!year || !month || !day || !hour || !minute) return null;
            return { date: `${year}-${month}-${day}`, time: `${pad(hour)}:${pad(minute)}` };
        } catch (error) {
            return null;
        }
    };

    const setHidden = (dialog, name, value) => {
        const field = dialog.querySelector(`input[name="${name}"]`);
        if (field) field.value = value;
    };

    const refreshIdempotency = (dialog) => {
        const field = dialog.querySelector('input[name="idempotency_key"]');
        if (field && window.crypto && typeof window.crypto.randomUUID === 'function') {
            field.value = window.crypto.randomUUID();
        }
        const evidence = dialog.querySelector('input[name="evidence_at"]');
        if (evidence) evidence.value = new Date().toISOString().slice(0, 19).replace('T', ' ');
    };

    const whatsappMessage = (opener) => {
        const template = document.getElementById('dzn-academy-whatsapp-template');
        let text = template ? (template.content ? template.content.textContent : template.textContent) : '';
        text = String(text || '').trim();
        const value = (name) => String(opener.getAttribute(name) || '');
        return text
            .split('{{name}}').join(value('data-student'))
            .split('{{teacher}}').join(value('data-teacher'))
            .split('{{course}}').join(value('data-course'))
            .split('{{portal_url}}').join(value('data-portal'));
    };

    const fillWhatsApp = (dialog, opener) => {
        const message = whatsappMessage(opener);
        const area = dialog.querySelector('[data-dzn-academy-message-text]');
        if (area) area.value = message;
        const phone = String(opener.getAttribute('data-phone') || '').trim();
        const digits = phone.replace(/[^0-9]/g, '');
        const link = dialog.querySelector('[data-dzn-academy-whatsapp-link]');
        if (link) {
            if (digits) {
                link.href = 'https://wa.me/' + digits + '?text=' + encodeURIComponent(message);
                link.removeAttribute('aria-disabled');
                link.classList.remove('is-disabled');
            } else {
                link.href = '#';
                link.setAttribute('aria-disabled', 'true');
                link.classList.add('is-disabled');
            }
        }
        const target = dialog.querySelector('[data-dzn-academy-whatsapp-target]');
        if (target) {
            target.textContent = digits
                ? `Send to ${phone} on WhatsApp. The reviewed message is prefilled; check it before sending.`
                : 'No mobile number is recorded for this Student. Copy the message and send it from WhatsApp manually.';
        }
    };

    const waitingMessage = (dialog, opener) => {
        const template = document.getElementById('dzn-academy-waiting-whatsapp-template');
        let text = template ? (template.content ? template.content.textContent : template.textContent) : '';
        text = String(text || '').trim();
        const value = (name) => String(opener.getAttribute(name) || '');
        const teacherSelect = dialog.querySelector('[data-dzn-academy-confirm-teacher]');
        let teacherName = '';
        if (teacherSelect && teacherSelect.selectedIndex >= 0) {
            teacherName = String(teacherSelect.options[teacherSelect.selectedIndex].textContent || '').split(' · ')[0].trim();
        }
        const dateField = dialog.querySelector('input[name="local_date"]');
        const timeField = dialog.querySelector('input[name="local_time"]');
        const date = dateField ? String(dateField.value || '') : '';
        const time = timeField ? String(timeField.value || '').slice(0, 5) : '';
        const zone = value('data-original-zone');
        const when = [date, time, zone].filter(Boolean).join(' · ');
        return text
            .split('{{name}}').join(value('data-student'))
            .split('{{teacher}}').join(teacherName)
            .split('{{course}}').join(value('data-course'))
            .split('{{when}}').join(when)
            .split('{{portal_url}}').join(value('data-portal'));
    };

    const fillWaitingMessage = (dialog, opener) => {
        const area = dialog.querySelector('[data-dzn-academy-waiting-message]');
        if (area) area.value = waitingMessage(dialog, opener);
    };

    const refreshAttendancePreview = (dialog, opener) => {
        const form = dialog.querySelector('form');
        const box = dialog.querySelector('[data-dzn-academy-attendance-preview]');
        const statusSelect = dialog.querySelector('select[name="attendance_status"]');
        const causeSelect = dialog.querySelector('select[name="cause_code"]');
        const nonce = dialog.querySelector('input[name="_wpnonce_preview"]');
        if (!form || !box || !statusSelect || !nonce) return;
        const status = String(statusSelect.value || '');
        if (causeSelect) {
            const isCancelled = status === 'cancelled';
            causeSelect.disabled = !isCancelled;
            if (!isCancelled) causeSelect.value = '';
        }
        const classId = opener.getAttribute('data-class-id') || '';
        const versionId = opener.getAttribute('data-schedule-version-id') || '';
        if (!classId || !versionId) return;
        const body = new URLSearchParams();
        body.set('action', 'dzn_academy_attendance_preview');
        body.set('_wpnonce_preview', String(nonce.value || ''));
        body.set('class_id', classId);
        body.set('schedule_version_id', versionId);
        body.set('attendance_status', status);
        body.set('cause_code', causeSelect ? String(causeSelect.value || '') : '');
        box.textContent = 'Checking the canonical consequences…';
        fetch(form.getAttribute('action') || '', { method: 'POST', credentials: 'same-origin', body })
            .then((response) => response.json())
            .then((payload) => {
                if (payload && payload.success && payload.data) {
                    const data = payload.data;
                    const parts = [];
                    if (data.message) parts.push(String(data.message));
                    if (data.blockers && data.blockers.length) parts.push('Blocked by: ' + data.blockers.join(', '));
                    box.textContent = parts.join(' ');
                    box.classList.toggle('dzn-academy-field__error', !data.ready);
                    return;
                }
                const message = payload && payload.data && payload.data.message ? String(payload.data.message) : 'The consequence preview could not be loaded.';
                box.textContent = message;
                box.classList.add('dzn-academy-field__error');
            })
            .catch(() => {
                box.textContent = 'The consequence preview could not be loaded. Review the current recorded state before applying a status.';
                box.classList.add('dzn-academy-field__error');
            });
    };

    const fillDialog = (dialog, opener) => {
        const operation = opener.getAttribute('data-dzn-academy-open') || '';
        setHidden(dialog, 'request_id', opener.getAttribute('data-request-id') || '');
        setHidden(dialog, 'confirmation_id', opener.getAttribute('data-confirmation-id') || '');
        setHidden(dialog, 'confirmation_version', opener.getAttribute('data-confirmation-version') || '');
        setHidden(dialog, 'class_id', opener.getAttribute('data-class-id') || '');
        setHidden(dialog, 'schedule_version_id', opener.getAttribute('data-schedule-version-id') || '');
        setHidden(dialog, 'assignment_id', opener.getAttribute('data-assignment-id') || '');
        setHidden(dialog, 'obligation_id', opener.getAttribute('data-obligation-id') || '');

        const student = opener.getAttribute('data-student') || 'this introduction';
        const classLabel = opener.getAttribute('data-class-label') || 'this class';
        const target = dialog.querySelector('[data-dzn-academy-target]');
        if (target) {
            if (operation === 'create') {
                target.textContent = 'Create an introduction for an existing Student. The Teacher agreement is recorded and the scheduling layer is a total-override attestation.';
            } else if (operation === 'create-class') {
                target.textContent = 'Create a standard class for an active canonical enrolment. The Lesson and schedule authorities check capacity and Teacher occupancy.';
            } else if (operation === 'create-direct-renewal') {
                target.textContent = 'Create a no-intro Enrolment: a canonical record, current Term, 12 scheduled sessions and the recurring pattern.';
            } else if (operation === 'create-instrument') {
                target.textContent = 'Create an instrument and its introductory and standard catalogue rows through the catalogue authority.';
            } else if (operation === 'enrol') {
                target.textContent = `Open the post-intro continuation for ${student} and queue the payment link.`;
            } else if (operation === 'decline') {
                target.textContent = `Record that ${student} is not continuing after the introduction.`;
            } else if (operation === 'whatsapp') {
                target.textContent = `Compose the reviewed continuation message for ${student}.`;
            } else if (operation === 'match') {
                target.textContent = `Match the unconfirmed request for ${student} to a Teacher.`;
            } else if (operation === 'confirm-booking') {
                target.textContent = `Book ${student} from the waiting list for a Teacher at the agreed day and time.`;
            } else if (operation === 'class-reschedule') {
                target.textContent = `Choose the new date, time and timezone for ${classLabel}.`;
            } else if (operation === 'class-cancel') {
                target.textContent = `Release and cancel ${classLabel}.`;
            } else if (operation === 'class-attendance') {
                target.textContent = `Apply a canonical attendance status for ${classLabel} through the attendance-review authority.`;
            } else if (operation === 'class-owed-replacement') {
                target.textContent = `Choose the exact date, start time and timezone for the academy-owed replacement of ${classLabel}. No date is preselected.`;
            } else {
                target.textContent = operation === 'allocate'
                    ? `Reallocate the confirmed introduction for ${student} to another Teacher.`
                    : `Choose the new local date, time and timezone for ${student}.`;
            }
        }

        if (operation === 'class-attendance') {
            const status = opener.getAttribute('data-attendance-status') || 'not recorded';
            const current = dialog.querySelector('[data-dzn-academy-current-attendance]');
            if (current) current.textContent = status;
            const select = dialog.querySelector('select[name="attendance_status"]');
            const cause = dialog.querySelector('select[name="cause_code"]');
            if (select) {
                const preset = opener.getAttribute('data-default-attendance-status');
                const options = select.options;
                const fallback = options && options.length ? String(options[0].value || '') : '';
                select.value = preset || fallback || 'delivered';
                select.onchange = () => refreshAttendancePreview(dialog, opener);
            }
            if (cause) cause.onchange = () => refreshAttendancePreview(dialog, opener);
            refreshAttendancePreview(dialog, opener);
        }
        if (operation === 'match') {
            const select = dialog.querySelector('[data-dzn-academy-requested-time]');
            if (select) {
                select.textContent = '';
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = 'Choose one of the requested times';
                select.appendChild(placeholder);
                let times = [];
                try {
                    times = JSON.parse(opener.getAttribute('data-dzn-academy-times') || '[]');
                } catch (error) {
                    times = [];
                }
                times.forEach((time, index) => {
                    const option = document.createElement('option');
                    option.value = String(time.id || '');
                    const date = String(time.local_date || '');
                    const clock = String(time.local_time || '').slice(0, 5);
                    const zone = String(time.timezone || '');
                    option.textContent = `${index + 1}. ${date} · ${clock}${zone ? ' · ' + zone : ''}`;
                    select.appendChild(option);
                });
            }
            const agreement = dialog.querySelector('input[name="agreement_at"]');
            if (agreement) agreement.value = new Date().toISOString().slice(0, 19).replace('T', ' ');
            return;
        }
        if (operation === 'confirm-booking') {
            const dateField = dialog.querySelector('input[name="local_date"]');
            const timeField = dialog.querySelector('input[name="local_time"]');
            const zoneHint = dialog.querySelector('[data-dzn-academy-confirm-zone]');
            const date = opener.getAttribute('data-original-date') || '';
            const time = opener.getAttribute('data-original-time') || '';
            const zone = opener.getAttribute('data-original-zone') || '';
            if (dateField && date) dateField.value = date;
            if (timeField && time) timeField.value = time;
            if (zoneHint) zoneHint.textContent = zone ? `The introduction keeps the Student's timezone: ${zone}.` : '';
            const agreement = dialog.querySelector('input[name="agreement_at"]');
            if (agreement) agreement.value = new Date().toISOString().slice(0, 19).replace('T', ' ');
            fillWaitingMessage(dialog, opener);
            return;
        }
        if (operation === 'whatsapp') {
            fillWhatsApp(dialog, opener);
            return;
        }
        if (['create', 'enrol', 'decline', 'class-cancel', 'class-attendance', 'create-class', 'create-direct-renewal', 'create-instrument'].includes(operation)) {
            refreshIdempotency(dialog);
            return;
        }

        if (operation === 'class-owed-replacement') {
            refreshIdempotency(dialog);
            // Never preselect a date, time or timezone for an owed replacement.
            const zoneField = dialog.querySelector('input[name="schedule_timezone"]');
            const dateField = dialog.querySelector('input[name="local_wall_date"]');
            const timeField = dialog.querySelector('input[name="local_wall_time"]');
            if (zoneField) zoneField.value = '';
            if (dateField) dateField.value = '';
            if (timeField) timeField.value = '';
            return;
        }

        if (operation === 'class-reschedule') {
            const zoneField = dialog.querySelector('input[name="schedule_timezone"]');
            const dateField = dialog.querySelector('input[name="local_wall_date"]');
            const timeField = dialog.querySelector('input[name="local_wall_time"]');
            const zone = opener.getAttribute('data-default-zone') || (zoneField ? zoneField.value : 'UTC');
            if (zoneField) zoneField.value = zone;
            const parts = instantParts(opener.getAttribute('data-start-utc') || '', zone);
            if (parts) {
                if (dateField) dateField.value = parts.date;
                if (timeField) timeField.value = parts.time;
            }
            return;
        }

        if (operation === 'allocate') {
            const select = dialog.querySelector('[data-dzn-academy-teacher]');
            if (select) {
                const teacherId = opener.getAttribute('data-teacher-id') || '';
                select.value = teacherId;
                if (select.value !== teacherId) select.value = '';
            }
        }

        if (operation === 'reschedule') {
            const zoneField = dialog.querySelector('input[name="timezone"]');
            const dateField = dialog.querySelector('input[name="local_date"]');
            const timeField = dialog.querySelector('input[name="local_time"]');
            const zone = opener.getAttribute('data-default-zone') || (zoneField ? zoneField.value : 'UTC');
            if (zoneField) zoneField.value = zone;
            const parts = instantParts(opener.getAttribute('data-start-utc') || '', zone);
            if (parts) {
                if (dateField) dateField.value = parts.date;
                if (timeField) timeField.value = parts.time;
            }
        }
    };

    const clockFormats = new Map();
    const clockFormatter = (zone) => {
        if (clockFormats.has(zone)) return clockFormats.get(zone);
        let formats = null;
        try {
            formats = {
                date: new Intl.DateTimeFormat('en-GB', {
                    timeZone: zone,
                    weekday: 'short',
                    day: 'numeric',
                    month: 'short',
                    year: 'numeric',
                }),
                time: new Intl.DateTimeFormat('en-GB', {
                    timeZone: zone,
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hourCycle: 'h23',
                }),
            };
        } catch (error) {
            formats = null;
        }
        clockFormats.set(zone, formats);
        return formats;
    };

    const tickClocks = () => {
        const now = new Date();
        document.querySelectorAll('[data-dzn-academy-clock]').forEach((clock) => {
            const zone = clock.getAttribute('data-zone') || 'UTC';
            const formats = clockFormatter(zone);
            if (!formats) return;
            const date = clock.querySelector('[data-dzn-clock-date]');
            const time = clock.querySelector('[data-dzn-clock-time]');
            if (date) date.textContent = formats.date.format(now);
            if (time) time.textContent = formats.time.format(now);
            clock.setAttribute('datetime', now.toISOString());
        });
    };

    document.addEventListener('click', (event) => {
        const toggler = event.target.closest('[data-dzn-academy-toggle]');
        if (toggler) {
            const panel = document.getElementById(toggler.getAttribute('data-dzn-academy-toggle') || '');
            if (!panel) return;
            const opening = panel.hasAttribute('hidden');
            if (opening) panel.removeAttribute('hidden');
            else panel.setAttribute('hidden', '');
            toggler.setAttribute('aria-expanded', opening ? 'true' : 'false');
            return;
        }

        const copier = event.target.closest('[data-dzn-academy-copy]');
        if (copier) {
            const dialog = copier.closest('dialog');
            const area = dialog ? (dialog.querySelector('[data-dzn-academy-message-text]') || dialog.querySelector('[data-dzn-academy-waiting-message]')) : null;
            if (area) {
                const done = () => {
                    const label = copier.textContent;
                    copier.textContent = 'Copied';
                    window.setTimeout(() => { copier.textContent = label; }, 1600);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(area.value).then(done).catch(() => area.select());
                } else {
                    area.select();
                }
            }
            return;
        }

        const blocked = event.target.closest('[data-dzn-academy-whatsapp-link][aria-disabled="true"]');
        if (blocked) {
            event.preventDefault();
            return;
        }

        const closer = event.target.closest('[data-dzn-academy-close]');
        if (closer) {
            const dialog = closer.closest('dialog');
            if (dialog) dialog.close();
            return;
        }

        const opener = event.target.closest('[data-dzn-academy-open]');
        if (!opener) return;
        const dialog = document.getElementById('dzn-academy-' + opener.getAttribute('data-dzn-academy-open'));
        if (!dialog || typeof dialog.showModal !== 'function') return;
        fillDialog(dialog, opener);
        dialog._dznOpener = opener;
        dialog.showModal();
        const first = dialog.querySelector('input:not([type="hidden"]), select');
        if (first) window.setTimeout(() => first.focus(), 0);
    });

    document.addEventListener('change', (event) => {
        const select = event.target.closest('[data-dzn-academy-class-enrolment]');
        if (!select) return;
        const dialog = select.closest('dialog');
        const option = select.options[select.selectedIndex];
        const zone = option ? String(option.getAttribute('data-timezone') || '') : '';
        const field = dialog ? dialog.querySelector('input[name="schedule_timezone"]') : null;
        const dateField = dialog ? dialog.querySelector('input[name="local_wall_date"]') : null;
        const timeField = dialog ? dialog.querySelector('input[name="local_wall_time"]') : null;
        const previousZone = field ? String(field.value || '') : '';
        if (field && zone && previousZone && previousZone !== zone && dateField && timeField && dateField.value && timeField.value) {
            const converted = convertWallClock(dateField.value, timeField.value, previousZone, zone);
            if (converted) {
                dateField.value = converted.date;
                timeField.value = converted.time;
            } else {
                dateField.value = '';
                timeField.value = '';
            }
        }
        if (field && zone) field.value = zone;
    });

    const refreshWaitingMessage = (event) => {
        const dialog = event.target.closest('dialog#dzn-academy-confirm-booking');
        if (!dialog || !dialog._dznOpener) return;
        if (event.target.matches('select[name="teacher_id"], input[name="local_date"], input[name="local_time"]')) {
            fillWaitingMessage(dialog, dialog._dznOpener);
        }
    };
    document.addEventListener('input', refreshWaitingMessage);
    document.addEventListener('change', refreshWaitingMessage);

    const STORAGE_KEY = 'dzn-academy:ui-state';

    const uiStorage = () => {
        try {
            return window.sessionStorage || null;
        } catch (error) {
            return null;
        }
    };

    const currentPage = () => {
        try {
            const search = String(window.location.search || '');
            const match = /[?&]page=([^&]+)/.exec(search);
            return match ? decodeURIComponent(match[1]) : String(window.location.pathname || '');
        } catch (error) {
            return '';
        }
    };

    /**
     * Applying an Academy action submits a form and reloads the page. Remember the
     * operator's scroll position and every disclosure they had opened so the fresh
     * page comes back to the same work instead of the top of the ledger.
     */
    const elementId = (element) => String(
        (element && typeof element.getAttribute === 'function' && element.getAttribute('id'))
        || (element && element.id)
        || ''
    );

    const saveInterfaceState = () => {
        const storage = uiStorage();
        if (!storage) return;
        const details = [];
        if (typeof document.querySelectorAll === 'function') {
            document.querySelectorAll('.dzn-academy details').forEach((element, index) => {
                if (!element.hasAttribute('open')) return;
                const id = elementId(element);
                details.push(id ? { id } : { index });
            });
        }
        const panels = [];
        if (typeof document.querySelectorAll === 'function') {
            document.querySelectorAll('[data-dzn-academy-toggle][aria-expanded="true"]').forEach((button) => {
                const panelId = button.getAttribute('data-dzn-academy-toggle') || '';
                if (panelId) panels.push(panelId);
            });
        }
        const state = {
            page: currentPage(),
            scrollY: Number(window.scrollY ?? window.pageYOffset ?? 0) || 0,
            details,
            panels,
        };
        try {
            storage.setItem(STORAGE_KEY, JSON.stringify(state));
        } catch (error) {
            // Storage can be unavailable or full; applying the action still proceeds.
        }
    };

    const restoreInterfaceState = () => {
        const storage = uiStorage();
        if (!storage) return;
        let state = null;
        try {
            const raw = storage.getItem(STORAGE_KEY);
            if (!raw) return;
            storage.removeItem(STORAGE_KEY);
            state = JSON.parse(raw);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') return;
        if (typeof document.querySelector !== 'function' || !document.querySelector('.dzn-academy')) return;
        if (typeof state.page === 'string' && state.page !== currentPage()) return;

        if (Array.isArray(state.details) && typeof document.querySelectorAll === 'function') {
            const details = document.querySelectorAll('.dzn-academy details');
            state.details.forEach((entry) => {
                let target = null;
                if (entry && typeof entry.id === 'string' && entry.id !== '') {
                    for (const element of details) {
                        if (element && elementId(element) === entry.id) {
                            target = element;
                            break;
                        }
                    }
                } else if (entry && Number.isInteger(entry.index)) {
                    target = details[entry.index] || null;
                }
                if (!target) return;
                target.setAttribute('open', '');
                target.open = true;
            });
        }

        if (Array.isArray(state.panels) && typeof document.querySelectorAll === 'function') {
            const buttons = document.querySelectorAll('[data-dzn-academy-toggle]');
            state.panels.forEach((panelId) => {
                for (const button of buttons) {
                    if (!button || button.getAttribute('data-dzn-academy-toggle') !== panelId) continue;
                    button.setAttribute('aria-expanded', 'true');
                }
                const panel = typeof document.getElementById === 'function' ? document.getElementById(panelId) : null;
                if (panel) panel.removeAttribute('hidden');
            });
        }

        const scrollY = Number(state.scrollY) || 0;
        const applyScroll = () => {
            if (typeof window.scrollTo === 'function') {
                try {
                    window.scrollTo({ top: scrollY, left: 0, behavior: 'instant' });
                } catch (error) {
                    window.scrollTo(0, scrollY);
                }
            }
        };
        if (typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(() => window.requestAnimationFrame(applyScroll));
        } else if (typeof window.setTimeout === 'function') {
            window.setTimeout(applyScroll, 0);
        }
    };

    const resetSubmitState = (form) => {
        form.removeAttribute('data-dzn-academy-submitting');
        form.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.disabled = false;
            if (button.dataset.dznAcademyLabel) {
                button.textContent = button.dataset.dznAcademyLabel;
                delete button.dataset.dznAcademyLabel;
            }
        });
    };

    document.addEventListener('submit', (event) => {
        const ownerForm = event.target.closest('form');
        if (ownerForm && typeof ownerForm.closest === 'function' && ownerForm.closest('.dzn-academy')) {
            saveInterfaceState();
        }
        const form = event.target.closest('dialog.dzn-academy-dialog form');
        if (!form) return;
        if (form.getAttribute('data-dzn-academy-submitting') === '1') {
            event.preventDefault();
            return;
        }
        form.setAttribute('data-dzn-academy-submitting', '1');
        form.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.dataset.dznAcademyLabel = button.textContent;
            button.disabled = true;
            button.textContent = 'Working…';
        });
    }, true);

    window.addEventListener('pageshow', () => {
        document.querySelectorAll('dialog.dzn-academy-dialog form[data-dzn-academy-submitting]').forEach(resetSubmitState);
    });

    document.querySelectorAll('dialog.dzn-academy-dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) dialog.close();
        });
    });

    restoreInterfaceState();
    tickClocks();
    window.setInterval(tickClocks, 1000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) tickClocks();
    });
})();
