(() => {
    'use strict';

    const pad = (value) => String(value).padStart(2, '0');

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

    const fillDialog = (dialog, opener) => {
        const operation = opener.getAttribute('data-dzn-academy-open') || '';
        setHidden(dialog, 'request_id', opener.getAttribute('data-request-id') || '');
        setHidden(dialog, 'confirmation_id', opener.getAttribute('data-confirmation-id') || '');
        setHidden(dialog, 'confirmation_version', opener.getAttribute('data-confirmation-version') || '');

        const student = opener.getAttribute('data-student') || 'this introduction';
        const target = dialog.querySelector('[data-dzn-academy-target]');
        if (target) {
            if (operation === 'create') {
                target.textContent = 'Create an introduction for an existing Student. The Teacher agreement is recorded and the scheduling layer is a total-override attestation.';
            } else {
                target.textContent = operation === 'allocate'
                    ? `Choose the Teacher who will deliver the introduction for ${student}.`
                    : `Choose the new local date, time and timezone for ${student}.`;
            }
        }

        if (operation === 'create') return;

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

    document.addEventListener('click', (event) => {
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
        dialog.showModal();
        const first = dialog.querySelector('input:not([type="hidden"]), select');
        if (first) window.setTimeout(() => first.focus(), 0);
    });

    document.querySelectorAll('dialog.dzn-academy-dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) dialog.close();
        });
    });
})();
