(() => {
  'use strict';
  const root = document.querySelector('[data-dzn-booking]');
  if (!root || !window.dznBooking) return;

  const instrument = root.querySelector('[data-instrument]');
  const timezone = root.querySelector('[data-timezone]');
  const calendar = root.querySelector('[data-calendar]');
  const calendarLabel = root.querySelector('[data-calendar-label]');
  const timeOptions = root.querySelector('[data-time-options]');
  const dayTimes = root.querySelector('[data-day-times]');
  const dayTitle = root.querySelector('[data-day-title]');
  const timesList = root.querySelector('[data-times]');
  const preferenceCount = root.querySelector('[data-preference-count]');
  const errorBox = root.querySelector('[data-error]');
  const country = root.querySelector('[data-contact="country"]');
  const iranWarnings = root.querySelectorAll('[data-iran-warning]');
  const iranDialog = root.querySelector('[data-iran-dialog]');
  const city = root.querySelector('[data-contact="city"]');
  const cityList = root.querySelector('[data-city-list]');
  const accountPassword = root.querySelector('[data-account-password]');
  const accountPasswordConfirmation = root.querySelector('[data-account-password-confirmation]');
  const prefilledCountry = country.value;
  let suggestedPhonePrefix = '';
  let availableTimes = [];
  let leadTimeNotice = '';
  let availabilityGridState = 'idle';
  let gridAvailabilityRequestId = 0;
  const slots = [];
  const bookingCalendar = root.dataset.calendar === 'persian' ? 'persian' : 'gregorian';
  const calendarLocale = bookingCalendar === 'persian' ? 'fa-IR-u-ca-persian' : 'fa-IR-u-ca-gregory';
  let idempotencyKey = '';
  let submissionPending = false;
  let iranAcknowledged = false;
  let availabilityRequestId = 0;
  let availabilityPreviewFailed = false;
  let availabilityPreviewPending = false;
  let availabilityPreviewController = null;
  let timezoneRefreshPending = false;
  let timezoneRefreshRequestId = 0;
  let selectedDate = '';
  let dateCursor;

  const focusField = (field) => {
    if (!field) return;
    // Settle on the control (and its inline message) instead of racing the step's smooth
    // scroll-to-top, which would otherwise leave the student at the wrong end of the card.
    field.focus({ preventScroll: true });
    field.scrollIntoView({ block: 'center' });
  };
  const isOffscreen = (element) => {
    const box = element.getBoundingClientRect();
    const viewport = window.innerHeight || document.documentElement.clientHeight;
    return box.bottom < 0 || box.top > viewport;
  };
  const showError = (message, action) => {
    errorBox.replaceChildren();
    if (message) errorBox.append(document.createTextNode(message));
    if (action && action.url) {
      const link = document.createElement('a');
      link.href = action.url;
      link.textContent = action.label || 'ورود به حساب';
      link.className = 'dzn-booking__error-link';
      errorBox.append(' ', link);
    }
    errorBox.hidden = !message;
    // The summary lives at the top of the card, so an error raised from the review step would
    // otherwise be invisible. Never hide a refusal off-screen.
    if (message && isOffscreen(errorBox)) errorBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  };
  // Field-level guidance: the browser's native bubble disappears and speaks the browser locale,
  // so every invalid control keeps a visible, Persian explanation next to it until it is fixed.
  const fieldErrors = new WeakMap();
  let fieldErrorSequence = 0;
  const fieldErrorNode = (field) => {
    const existing = fieldErrors.get(field);
    if (existing) return existing;
    const anchor = field.type === 'checkbox' || field.type === 'radio' ? (field.closest('label') || field) : field;
    const node = document.createElement('p');
    node.className = 'dzn-booking__field-error';
    node.setAttribute('data-field-error', '');
    node.setAttribute('role', 'alert');
    node.hidden = true;
    anchor.insertAdjacentElement('afterend', node);
    const describedBy = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    let errorId = (field.id || 'dzn-booking-field-' + (++fieldErrorSequence)) + '-error';
    if (document.getElementById(errorId)) errorId = 'dzn-booking-field-' + (++fieldErrorSequence) + '-error';
    node.id = errorId;
    if (!describedBy.includes(errorId)) field.setAttribute('aria-describedby', describedBy.concat(errorId).join(' '));
    fieldErrors.set(field, node);
    return node;
  };
  const setFieldError = (field, message) => {
    const node = fieldErrorNode(field);
    node.textContent = message;
    node.hidden = false;
    field.setAttribute('aria-invalid', 'true');
  };
  const clearFieldError = (field) => {
    const node = fieldErrors.get(field);
    if (node) { node.hidden = true; node.textContent = ''; }
    field.removeAttribute('aria-invalid');
  };
  const validityMessage = (field) => {
    const validity = field.validity;
    if (validity.valueMissing && field.hasAttribute('data-adult-attested')) return 'برای ادامه باید تأیید کنید که ۱۸ سال یا بیشتر دارید.';
    if (validity.valueMissing && (field.type === 'checkbox' || field.type === 'radio')) return 'برای ادامه، این گزینه را علامت بزنید.';
    if (validity.valueMissing) return 'این بخش الزامی است؛ لطفاً آن را کامل کنید.';
    if (validity.tooShort) return 'این بخش باید دست‌کم ' + faDigits(field.minLength) + ' نویسه داشته باشد.';
    if (validity.tooLong) return 'این بخش نباید بیش از ' + faDigits(field.maxLength) + ' نویسه باشد.';
    if (validity.typeMismatch && field.type === 'email') return 'ایمیل را به شکل name@example.com وارد کنید.';
    if (validity.typeMismatch && field.type === 'tel') return 'شمارهٔ موبایل را با پیش‌شمارهٔ بین‌المللی وارد کنید؛ مثلاً +61 412 345 678.';
    if (validity.patternMismatch) return 'قالب این بخش درست نیست؛ آن را مطابق نمونهٔ کنار بخش وارد کنید.';
    if (validity.customError && field.validationMessage) return field.validationMessage;
    return 'مقدار این بخش معتبر نیست؛ لطفاً آن را بررسی کنید.';
  };
  // Re-rendering a step must never move the page under the student's pointer
  // or keyboard focus. Capture the viewport and restore it after the DOM work.
  const keepViewport = (callback) => {
    const scrollX = window.scrollX;
    const scrollY = window.scrollY;
    callback();
    if (window.scrollX !== scrollX || window.scrollY !== scrollY) window.scrollTo(scrollX, scrollY);
  };
  const selectedOption = () => instrument.options[instrument.selectedIndex];
  const activeInstrument = () => instrument.value && selectedOption().dataset.course;
  const apiUrl = (path) => String(dznBooking.apiRoot).replace(/\/?$/, '/') + path;
  const fetchWithTimeout = async (url, options, consumeResponse, externalSignal) => {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 15000);
    const abort = () => controller.abort();
    if (externalSignal) {
      if (externalSignal.aborted) controller.abort();
      else externalSignal.addEventListener('abort', abort, { once: true });
    }
    try {
      const response = await fetch(url, { ...options, signal: controller.signal });
      return await consumeResponse(response);
    }
    finally {
      window.clearTimeout(timeout);
      if (externalSignal) externalSignal.removeEventListener('abort', abort);
    }
  };
  const detectZone = () => {
    try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { return ''; }
  };
  const localDate = (value) => value.getFullYear() + '-' + String(value.getMonth() + 1).padStart(2, '0') + '-' + String(value.getDate()).padStart(2, '0');
  const parseDate = (value) => {
    const parts = value.split('-').map(Number);
    return new Date(parts[0], parts[1] - 1, parts[2]);
  };
  const tomorrow = new Date();
  tomorrow.setHours(0, 0, 0, 0);
  tomorrow.setDate(tomorrow.getDate() + 1);
  const latest = new Date(tomorrow);
  const horizonDays = Math.max(1, Number(window.dznBooking?.horizonDays) || 90);
  latest.setDate(latest.getDate() + (horizonDays - 1));
  const minDate = localDate(tomorrow);
  const maxDate = localDate(latest);
  const detectedZone = detectZone();
  if (!timezone.dataset.prefilled && detectedZone && Array.from(timezone.options).some((option) => option.value === detectedZone)) timezone.value = detectedZone;
  dateCursor = new Date(tomorrow.getFullYear(), tomorrow.getMonth(), 1);

  const copy = {
    strong: ['تناسب زمانی خوب', 'is-strong'],
    possible: ['امکان محدود یا احتمالی', 'is-possible'],
    none: ['تطابق فعلی ندارد؛ همچنان قابل درخواست', 'is-none'],
    blocked: ['این زمان طبق سیاست دلنوازان قابل درخواست نیست', 'is-blocked'],
    checking: ['در حال بررسی زمان', 'is-checking'],
    failed: ['بررسی انجام نشد', 'is-error']
  };
  const faDigits = (value) => String(value).replace(/[0-9]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
  const selectedDateLabel = (value) => new Intl.DateTimeFormat('fa-IR-u-ca-gregory', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(value + 'T12:00:00Z'));
  const teacherTimeText = (slot) => {
    const times = Array.isArray(slot.teacher_times) ? slot.teacher_times : [];
    if (!times.length) return slot.status === 'none' ? 'برای این زمان هنوز مدرس منطبق پیدا نشده است؛ زمان محلی مدرس پس از هماهنگی مشخص می‌شود.' : '';
    const labels = times.map((time) => {
      try {
        return new Intl.DateTimeFormat('fa-IR', { weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit', timeZoneName: 'long', timeZone: time.timezone }).format(new Date(time.starts_at_utc.replace(' ', 'T') + 'Z'));
      } catch { return ''; }
    }).filter(Boolean);
    return labels.length ? 'به وقت مدرس: ' + labels.join(' · ') : '';
  };
  const formatZoneTime = (utc, timezone) => {
    try {
      return new Intl.DateTimeFormat('fa-IR', { hour: 'numeric', minute: '2-digit', timeZone: timezone }).format(new Date(utc.replace(' ', 'T') + 'Z'));
    } catch { return ''; }
  };
  const formatZoneDate = (utc, timezone) => {
    try {
      return new Intl.DateTimeFormat(calendarLocale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: timezone }).format(new Date(utc.replace(' ', 'T') + 'Z'));
    } catch { return ''; }
  };
  const formatTeacherClock = (utc, timezone) => {
    try {
      const parts = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: timezone }).format(new Date(utc.replace(' ', 'T') + 'Z')).split(':');
      const hour = Number(parts[0]);
      const minute = Number(parts[1]);
      const period = hour < 4 ? 'بامداد' : hour < 12 ? 'صبح' : hour === 12 ? 'ظهر' : hour < 16 ? 'بعدازظهر' : hour < 20 ? 'عصر' : 'شب';
      const twelveHour = hour % 12 === 0 ? 12 : hour % 12;
      const clock = minute === 0 ? faDigits(twelveHour) : faDigits(twelveHour) + ':' + faDigits(String(minute).padStart(2, '0'));
      return clock + ' ' + period;
    } catch { return ''; }
  };
  const quietHoursText = (slot) => {
    const advisory = slot.quiet_hours;
    if (!advisory || !advisory.enabled || advisory.scope === 'none' || !Array.isArray(advisory.candidates)) return '';
    const affected = advisory.candidates.filter((candidate) => candidate && candidate.applies);
    if (!affected.length) return '';
    const teacherTimes = [];
    const ranges = [];
    const rangeZones = new Map();
    const studentTimezone = timezone.value;
    affected.forEach((candidate) => {
      const teacherTime = formatTeacherClock(candidate.starts_at_utc, candidate.timezone);
      const teacherLabel = teacherTime
        ? teacherTime + (Number(advisory.candidate_count) > 1 ? ' (' + candidate.timezone.replace(/_/g, ' ') + ')' : '')
        : '';
      if (teacherLabel && !teacherTimes.includes(teacherLabel)) teacherTimes.push(teacherLabel);
      if (!candidate.student_range_available || !candidate.student_quiet_start_at_utc || !candidate.student_quiet_end_at_utc) return;
      const start = formatZoneTime(candidate.student_quiet_start_at_utc, studentTimezone);
      const end = formatZoneTime(candidate.student_quiet_end_at_utc, studentTimezone);
      if (!start || !end) return;
      const startDate = formatZoneDate(candidate.student_quiet_start_at_utc, studentTimezone);
      const endDate = formatZoneDate(candidate.student_quiet_end_at_utc, studentTimezone);
      const label = (candidate.student_crosses_midnight && startDate !== endDate)
        ? startDate + ' ' + start + ' تا ' + endDate + ' ' + end
        : end + '-' + start;
      if (!rangeZones.has(label)) { rangeZones.set(label, new Set()); ranges.push(label); }
      rangeZones.get(label).add(candidate.timezone.replace(/_/g, ' '));
    });
    const teacherClock = teacherTimes.length ? teacherTimes.join(' / ') : '';
    const rangeText = ranges.length
      ? ranges.map((label) => label + (ranges.length > 1 ? ' (' + Array.from(rangeZones.get(label)).join('، ') + ')' : '')).join(' و ')
      : '';
    if (advisory.scope === 'some') {
      return 'زمان انتخابی برای برخی از مدرسان بالقوه در بازهٔ ساعت‌های آرام است. زمان انتخابی به وقت مدرسان: ' + teacherClock + '. پیشنهاد می‌کنیم زمانی خارج از بازه زمانی ' + rangeText + ' به وقت شما را انتخاب کنید.';
    }
    const teacherLabel = affected.length > 1 ? 'مدرسان بالقوه' : 'مدرس';
    return 'زمان انتخابی به وقت ' + teacherLabel + ' ' + teacherClock + '، پیشنهاد می‌کنیم زمانی خارج از بازه زمانی ' + (rangeText || 'ساعت‌های آرام') + ' به وقت شما را انتخاب کنید.';
  };
  const appendQuietHours = (slot, container) => {
    const text = quietHoursText(slot);
    if (!text) return;
    const note = document.createElement('p');
    note.className = 'dzn-booking__quiet-hours';
    note.setAttribute('role', 'note');
    note.textContent = text;
    container.append(note);
  };
  const phoneExamples = { AU: '+61', BR: '+55', IR: '+98', CA: '+1', US: '+1', GB: '+44', NZ: '+64', DE: '+49', FR: '+33', TR: '+90', AE: '+971', SE: '+46' };
  const updatePhoneHint = () => {
    const hint = root.querySelector('[data-phone-hint]');
    const mobile = root.querySelector('[data-contact="mobile"]');
    const prefix = phoneExamples[country.value] || '+…';
    if (hint) hint.textContent = 'کد تماس بین‌المللی را وارد کنید؛ برای این کشور معمولاً ' + prefix + '.';
    if (mobile) {
      mobile.placeholder = prefix + ' …';
      const current = mobile.value.trim();
      if ((!current || current === suggestedPhonePrefix) && prefix !== '+…') mobile.value = prefix;
    }
    // An unsupported country's generic placeholder is not a real suggestion.
    // Retain the last concrete prefix so a later supported-country change can
    // still replace it, provided the student has not edited the number.
    if (prefix !== '+…') suggestedPhonePrefix = prefix;
  };

  const isIran = () => country.value === 'IR';
  const syncIranWarning = () => {
    iranWarnings.forEach((node) => { node.hidden = !isIran(); });
    if (!isIran()) iranAcknowledged = false;
  };
  const confirmIran = () => {
    if (!isIran() || iranAcknowledged) return Promise.resolve(true);
    if (!iranDialog || typeof iranDialog.showModal !== 'function') {
      iranAcknowledged = true;
      return Promise.resolve(true);
    }
    return new Promise((resolve) => {
      const onClose = () => {
        iranDialog.removeEventListener('close', onClose);
        const proceed = iranDialog.returnValue === 'continue';
        if (proceed) iranAcknowledged = true;
        resolve(proceed);
      };
      iranDialog.returnValue = '';
      iranDialog.addEventListener('close', onClose);
      iranDialog.showModal();
    });
  };
  if (iranDialog) {
    iranDialog.querySelector('[data-iran-continue]')?.addEventListener('click', () => iranDialog.close('continue'));
    iranDialog.querySelector('[data-iran-cancel]')?.addEventListener('click', () => iranDialog.close('cancel'));
    iranDialog.addEventListener('click', (event) => { if (event.target === iranDialog) iranDialog.close('cancel'); });
  }

  const countryCodes = 'AF AL DZ AD AO AG AR AM AU AT AZ BS BH BD BB BY BE BZ BJ BT BO BA BW BR BN BG BF BI CV KH CM CA CF TD CL CN CO KM CG CD CR CI HR CU CY CZ DK DJ DM DO EC EG SV GQ ER EE SZ ET FJ FI FR GA GM GE DE GH GR GD GT GN GW GY HT HN HU IS IN ID IR IQ IE IL IT JM JP JO KZ KE KI XK KW KG LA LV LB LS LR LY LI LT LU MG MW MY MV ML MT MH MR MU MX FM MD MC MN ME MA MZ MM NA NR NP NL NZ NI NE NG KP MK NO OM PK PW PA PG PY PE PH PL PT QA RO RU RW KN LC VC WS SM ST SA SN RS SC SL SG SK SI SB SO ZA KR SS ES LK SD SR SE CH SY TW TJ TZ TH TL TG TO TT TN TR TM TV UG UA AE GB US UY UZ VU VA VE VN YE ZM ZW'.split(' ');
  const citiesByCountry = {
    AU: ['Brisbane','Sydney','Melbourne','Perth','Adelaide','Gold Coast','Canberra','Hobart','Darwin'],
    NZ: ['Auckland','Wellington','Christchurch','Hamilton','Tauranga','Dunedin'],
    US: ['New York','Los Angeles','Chicago','Houston','San Francisco','Seattle','Boston','Washington'],
    CA: ['Toronto','Vancouver','Montreal','Calgary','Ottawa','Edmonton'],
    GB: ['London','Manchester','Birmingham','Glasgow','Edinburgh','Liverpool'],
    DE: ['Berlin','Hamburg','Munich','Frankfurt','Cologne'],
    FR: ['Paris','Lyon','Marseille','Toulouse','Nice'],
    SE: ['Stockholm','Gothenburg','Malmo','Uppsala'],
    TR: ['Istanbul','Ankara','Izmir','Antalya'],
    AE: ['Dubai','Abu Dhabi','Sharjah','Ajman'],
    BR: ['Sao Paulo','Rio de Janeiro','Brasilia','Curitiba'],
    IR: ['Tehran','Mashhad','Isfahan','Shiraz','Tabriz']
  };
  const populateCities = () => {
    if (!cityList) return;
    cityList.replaceChildren();
    (citiesByCountry[country.value] || []).forEach((name) => cityList.append(new Option(name)));
    city.placeholder = (citiesByCountry[country.value] || []).length ? 'انتخاب یا تایپ شهر' : 'نام شهر';
  };

  const populateCountries = () => {
    const keep = country.querySelector('option[value=""]');
    country.replaceChildren(keep || new Option('انتخاب کشور', ''));
    const names = new Intl.DisplayNames(['fa'], { type: 'region' });
    const serviceCodes = ['AU','NZ','US','CA','GB','DE','FR','SE','TR','AE','IR','BR'];
    const serviceGroup = document.createElement('optgroup');
    serviceGroup.label = 'مناطق اصلی خدمات دلنوازان';
    serviceCodes.forEach((code) => serviceGroup.append(new Option(names.of(code) || code, code)));
    country.append(serviceGroup);
    const allGroup = document.createElement('optgroup');
    allGroup.label = 'همهٔ کشورها';
    countryCodes.filter((code) => !serviceCodes.includes(code))
      .map((code) => ({ code, name: names.of(code) || code }))
      .sort((left, right) => left.name.localeCompare(right.name, 'fa'))
      .forEach(({ code, name }) => allGroup.append(new Option(name, code)));
    country.append(allGroup);
    let region = '';
    try { region = new Intl.Locale(navigator.language).region || ''; } catch { /* browser language has no region */ }
    if (!region) {
      if ((detectedZone || '').startsWith('Australia/')) region = 'AU';
      else if ((detectedZone || '').startsWith('Pacific/')) region = 'NZ';
      else if (detectedZone === 'Asia/Tehran') region = 'IR';
    }
    if (prefilledCountry && country.querySelector('option[value="' + prefilledCountry + '"]')) country.value = prefilledCountry;
    else if (region && country.querySelector('option[value="' + region + '"]')) country.value = region;
    updatePhoneHint();
    populateCities();
  };
  populateCountries();
  syncIranWarning();
  country.addEventListener('change', () => { updatePhoneHint(); city.value = ''; populateCities(); syncIranWarning(); });

  const renderCalendarView = () => {
    calendar.replaceChildren();
    calendarLabel.textContent = new Intl.DateTimeFormat('fa-IR-u-ca-gregory', { month: 'long', year: 'numeric' }).format(dateCursor);
    const weekdays = root.querySelector('[data-calendar-weekdays]');
    if (!weekdays.children.length) {
      ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'].forEach((name) => {
        const item = document.createElement('span');
        item.textContent = name;
        weekdays.append(item);
      });
    }
    const firstDay = new Date(dateCursor.getFullYear(), dateCursor.getMonth(), 1);
    const offset = (firstDay.getDay() + 1) % 7;
    const cellStart = new Date(firstDay);
    cellStart.setDate(firstDay.getDate() - offset);
    for (let i = 0; i < 42; i += 1) {
      const value = new Date(cellStart);
      value.setDate(cellStart.getDate() + i);
      const key = localDate(value);
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'dzn-booking__calendar-day';
      button.textContent = faDigits(value.getDate());
      button.disabled = key < minDate || key > maxDate || value.getMonth() !== dateCursor.getMonth();
      button.setAttribute('aria-label', selectedDateLabel(key));
      button.setAttribute('aria-pressed', key === selectedDate ? 'true' : 'false');
      if (value.getMonth() !== dateCursor.getMonth()) button.classList.add('is-outside');
      if (key === selectedDate) button.classList.add('is-selected');

      button.addEventListener('click', () => {
        selectedDate = key;
        dayTitle.textContent = selectedDateLabel(key);
        dayTimes.hidden = false;
        renderTimeOptions();
        renderCalendar();
        const selectedDay = calendar.querySelector('.dzn-booking__calendar-day.is-selected');
        if (selectedDay) selectedDay.focus({ preventScroll: true });
        refreshAvailabilityGrid();
      });
      calendar.append(button);
    }
    const previous = root.querySelector('[data-calendar-prev]');
    const next = root.querySelector('[data-calendar-next]');
    previous.disabled = dateCursor.getFullYear() === tomorrow.getFullYear() && dateCursor.getMonth() === tomorrow.getMonth();
    const maxMonth = new Date(latest.getFullYear(), latest.getMonth(), 1);
    next.disabled = dateCursor >= maxMonth;
  };
  const renderCalendar = () => keepViewport(renderCalendarView);
  const renderTimeOptionsView = () => {
    timeOptions.replaceChildren();
    if (!selectedDate) return;
    if (availabilityGridState === 'loading') {
      const status = document.createElement('p');
      status.className = 'dzn-booking__availability-status';
      status.textContent = 'در حال دریافت زمان‌های قابل درخواست…';
      timeOptions.append(status);
      return;
    }
    if (availabilityGridState === 'error') {
      const status = document.createElement('p');
      status.className = 'dzn-booking__availability-status is-error';
      status.textContent = 'زمان‌های قابل درخواست دریافت نشد. لطفاً دوباره تلاش کنید.';
      timeOptions.append(status);
      return;
    }
    if (!availableTimes.length) {
      const status = document.createElement('p');
      status.className = 'dzn-booking__availability-status' + (leadTimeNotice ? ' is-lead-time' : '');
      status.textContent = leadTimeNotice || 'برای این روز زمان قابل درخواستی وجود ندارد.';
      timeOptions.append(status);
      return;
    }
    const buttons = document.createElement('div');
    buttons.className = 'dzn-booking__time-buttons';
    availableTimes.forEach((row) => {
      const value = row.local_start_time;
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = faDigits(value);
      const existingIndex = slots.findIndex((slot) => slot.local_date === selectedDate && slot.local_start_time === value);
      button.className = 'dzn-booking__time-option is-' + row.status;
      button.setAttribute('dir', 'ltr');
      if (existingIndex >= 0) {
        const priority = faDigits(existingIndex + 1);
        button.classList.add('is-preference');
        button.dataset.priority = priority;
        button.setAttribute('aria-label', 'اولویت ' + priority + ' · ' + faDigits(value));
      }
      button.disabled = slots.length >= 3 || existingIndex >= 0;
      button.addEventListener('click', () => addPreference(value, row.status));
      buttons.append(button);
    });
    timeOptions.append(buttons);
  };
  const renderTimeOptions = () => keepViewport(renderTimeOptionsView);

  const refreshAvailabilityGrid = async () => {
    const requestId = ++gridAvailabilityRequestId;
    availableTimes = [];
    leadTimeNotice = '';
    if (!activeInstrument() || !selectedDate || !timezone.value) {
      availabilityGridState = 'idle';
      renderTimeOptions();
      return false;
    }
    availabilityGridState = 'loading';
    renderTimeOptions();
    try {
      const response = await fetch(apiUrl('delnavazan-platform/v1/booking-availability/day'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          instrument_id: Number(instrument.value),
          course_id: Number(selectedOption().dataset.course),
          local_date: selectedDate,
          timezone: timezone.value
        })
      });
      const result = await response.json();
      if (!response.ok || !Array.isArray(result.times) || result.local_date !== selectedDate || result.timezone !== timezone.value) throw new Error('availability_grid_failed');
      if (requestId !== gridAvailabilityRequestId) return false;
      const seen = new Set();
      availableTimes = result.times.filter((row) => {
        if (!row || typeof row.local_start_time !== 'string' || !['strong', 'possible', 'none'].includes(row.status)) return false;
        if (seen.has(row.local_start_time)) return false;
        seen.add(row.local_start_time);
        return true;
      });
      const leadTimeOmitted = Number(result.lead_time_omitted) || 0;
      const leadTimeHours = Number(result.lead_time_hours) || 25;
      const earliestStart = typeof result.minimum_start_local === 'string' ? faDigits(result.minimum_start_local.replace(' ', '، ساعت ')) : '';
      leadTimeNotice = !availableTimes.length && leadTimeOmitted > 0
        ? 'برای این روز زمان قابل درخواستی با حداقل ' + faDigits(leadTimeHours) + ' ساعت فاصله باقی نمانده است.' + (earliestStart ? ' نزدیک‌ترین زمان قابل درخواست بعد از ' + earliestStart + ' است.' : '') + ' روز دیگری را انتخاب کنید.'
        : '';
      availabilityGridState = 'ready';
      const allowed = new Map(availableTimes.map((row) => [row.local_start_time, row.status]));
      for (let index = slots.length - 1; index >= 0; index -= 1) {
        const slot = slots[index];
        if (slot.local_date !== selectedDate) continue;
        if (!allowed.has(slot.local_start_time)) slots.splice(index, 1);
        else slot.status = allowed.get(slot.local_start_time);
      }
      renderSlots();
      renderTimeOptions();
      return true;
    } catch {
      if (requestId !== gridAvailabilityRequestId) return false;
      availableTimes = [];
      leadTimeNotice = '';
      availabilityGridState = 'error';
      renderTimeOptions();
      return false;
    }
  };
  const renderSlotsView = () => {
    timesList.replaceChildren();
    slots.forEach((slot, index) => {
      const item = document.createElement('li');
      item.className = 'dzn-booking__time';
      const details = document.createElement('div');
      const rank = document.createElement('span');
      rank.className = 'dzn-booking__preference-rank';
      rank.textContent = 'اولویت ' + faDigits(index + 1);
      const heading = document.createElement('strong');
      heading.textContent = selectedDateLabel(slot.local_date) + '، ساعت ' + faDigits(slot.local_start_time);
      const state = availabilityPreviewPending ? copy.checking : (availabilityPreviewFailed ? copy.failed : copy[slot.status]);
      details.append(rank, heading);
      if (state) {
        const badge = document.createElement('span');
        badge.className = 'dzn-booking__badge ' + state[1];
        badge.textContent = state[0];
        details.append(badge);
      }
      if (availabilityPreviewFailed && !availabilityPreviewPending) {
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'dzn-booking__retry-availability';
        retry.textContent = 'تلاش دوباره';
        retry.addEventListener('click', () => { assessSlots(); });
        details.append(retry);
      }
      const teacherTime = teacherTimeText(slot);
      if (teacherTime) {
        const note = document.createElement('small');
        note.className = 'dzn-booking__teacher-time';
        note.textContent = teacherTime;
        details.append(note);
      }
      appendQuietHours(slot, details);
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'dzn-booking__remove';
      remove.textContent = 'حذف';
      remove.setAttribute('aria-label', 'حذف زمان اولویت ' + (index + 1));
      remove.addEventListener('click', () => {
        invalidateAvailabilityPreview();
        slots.splice(index, 1);
        renderSlots();
        renderTimeOptions();
        renderCalendar();
      });
      item.append(details, remove);
      timesList.append(item);
    });
    preferenceCount.textContent = faDigits(slots.length) + ' از ۳';
  };
  const renderSlots = () => keepViewport(renderSlotsView);
  const invalidateAvailabilityPreview = () => {
    availabilityRequestId += 1;
    if (availabilityPreviewController) availabilityPreviewController.abort();
    availabilityPreviewController = null;
    availabilityPreviewPending = false;
    availabilityPreviewFailed = false;
  };
  const assessSlots = async () => {
    invalidateAvailabilityPreview();
    const requestId = availabilityRequestId;
    availabilityPreviewFailed = false;
    if (!activeInstrument() || !slots.length || !timezone.value) {
      availabilityPreviewPending = false;
      renderSlots();
      return false;
    }
    const controller = new AbortController();
    availabilityPreviewController = controller;
    availabilityPreviewPending = true;
    slots.forEach((slot) => { slot.quiet_hours = null; });
    const requestedSlots = slots.map((slot) => ({ local_date: slot.local_date, local_start_time: slot.local_start_time }));
    const requestTimezone = timezone.value;
    const requestInstrument = instrument.value;
    renderSlots();
    try {
      const { response, result } = await fetchWithTimeout(apiUrl('delnavazan-platform/v1/booking-availability/preview'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          instrument_id: Number(instrument.value),
          course_id: Number(selectedOption().dataset.course),
          requested_times: requestedSlots.map((slot) => ({ local_date: slot.local_date, local_start_time: slot.local_start_time, timezone: timezone.value }))
        })
      }, async (response) => ({ response, result: await response.json() }), controller.signal);
      if (!response.ok || !Array.isArray(result.times) || result.times.length !== requestedSlots.length || result.times.some((row) => !row || !['strong', 'possible', 'none', 'blocked'].includes(row.status))) throw new Error('availability_check_failed');
      if (requestId !== availabilityRequestId) return false;
      if (requestTimezone !== timezone.value || requestInstrument !== instrument.value || requestedSlots.length !== slots.length || requestedSlots.some((item, index) => !slots[index] || item.local_date !== slots[index].local_date || item.local_start_time !== slots[index].local_start_time)) {
        availabilityPreviewPending = false;
        availabilityPreviewController = null;
        renderSlots();
        return false;
      }
      availabilityPreviewPending = false;
      availabilityPreviewController = null;
      result.times.forEach((row, index) => {
        if (slots[index]) {
          slots[index].status = row.status;
          slots[index].teacher_times = Array.isArray(row.teacher_times) ? row.teacher_times.filter((time) => time && typeof time.timezone === 'string' && typeof time.starts_at_utc === 'string') : [];
          slots[index].quiet_hours = row.quiet_hours && typeof row.quiet_hours === 'object' ? row.quiet_hours : null;
          if (row.status === 'blocked' && row.reason_code === 'lead_time_too_short') {
            const hours = Number(row.lead_time_hours) || 25;
            const earliest = typeof row.minimum_start_local === 'string' ? row.minimum_start_local.replace(' ', '، ساعت ') : '';
            showError('برای رزرو کلاس آشنایی حداقل ' + faDigits(hours) + ' ساعت فاصله لازم است؛ نزدیک‌ترین زمان قابل درخواست' + (earliest ? ' بعد از ' + faDigits(earliest) : '') + ' است.');
          }
        }
      });
      renderSlots();
      const blocked = slots.filter((slot) => slot.status === 'blocked');
      if (blocked.length) {
        blocked.forEach((slot) => slots.splice(slots.indexOf(slot), 1));
        renderSlots();
        await refreshAvailabilityGrid();
        renderTimeOptions();
        renderCalendar();
        return false;
      }
      return true;
    } catch {
      if (requestId !== availabilityRequestId) return false;
      availabilityPreviewPending = false;
      availabilityPreviewController = null;
      availabilityPreviewFailed = true;
      slots.forEach((slot) => { slot.teacher_times = []; slot.quiet_hours = null; });
    }
    renderSlots();
    renderTimeOptions();
    renderCalendar();
    return false;
  };

  const addPreference = async (value, status) => {
    showError('');
    if (!activeInstrument()) { showError('ابتدا ساز موردنظر را انتخاب کنید.'); goTo('instrument'); return; }
    if (!selectedDate || !timezone.value) { showError('روز و منطقهٔ زمانی را انتخاب کنید.'); return; }
    if (slots.length >= 3) { showError('حداکثر سه زمان پیشنهادی می‌توانید اضافه کنید.'); return; }
    if (slots.some((slot) => slot.local_date === selectedDate && slot.local_start_time === value)) { showError('این زمان را قبلاً اضافه کرده‌اید.'); return; }
    if (availabilityGridState !== 'ready' || !availableTimes.some((row) => row.local_start_time === value)) { showError('این زمان در فهرست قابل درخواست فعلی نیست.'); return; }
    slots.push({ local_date: selectedDate, local_start_time: value, status: status || 'none', teacher_times: [], quiet_hours: null });
    renderSlots();
    renderTimeOptions();
    renderCalendar();
    await assessSlots();
  };

  root.querySelector('[data-calendar-prev]').addEventListener('click', () => {
    dateCursor = new Date(dateCursor.getFullYear(), dateCursor.getMonth() - 1, 1);
    renderCalendar();
  });
  root.querySelector('[data-calendar-next]').addEventListener('click', () => {
    dateCursor = new Date(dateCursor.getFullYear(), dateCursor.getMonth() + 1, 1);
    renderCalendar();
  });
  instrument.addEventListener('change', () => {
    invalidateAvailabilityPreview();
    slots.splice(0);
    availableTimes = [];
    availabilityGridState = 'idle';
    renderSlots();
    renderTimeOptions();
    renderCalendar();
    root.querySelectorAll('[data-instrument-choice]').forEach((button) => {
      const selected = button.dataset.instrumentChoice === instrument.value;
      button.classList.toggle('is-selected', selected);
      button.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
  });
  root.querySelectorAll('[data-instrument-choice]').forEach((button) => {
    button.addEventListener('click', () => {
      instrument.value = button.dataset.instrumentChoice;
      instrument.dispatchEvent(new Event('change', { bubbles: true }));
      goTo('availability');
      refreshAvailabilityGrid();
    });
  });
  const currentStep = () => root.querySelector('.dzn-booking__step.is-active')?.dataset.step || 'instrument';
  const goTo = (name) => {
    showError('');
    root.querySelectorAll('.dzn-booking__step').forEach((section) => {
      const active = section.dataset.step === name;
      section.hidden = !active;
      section.classList.toggle('is-active', active);
    });
    const sequence = ['instrument', 'availability', 'contact', 'review'];
    const progressStep = name === 'review' || name === 'success' ? 'contact' : name;
    root.querySelectorAll('[data-progress]').forEach((item) => {
      item.classList.toggle('is-current', item.dataset.progress === progressStep);
      item.classList.toggle('is-done', sequence.indexOf(item.dataset.progress) < sequence.indexOf(name));
    });
    const heading = root.querySelector('[data-step="' + name + '"] h2');
    if (heading) heading.focus({ preventScroll: true });
    // A new step begins at the top of the page. Only in-step re-renders keep
    // the viewport still, so the student is not left halfway down the page.
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };
  const validateSection = (step) => {
    const section = root.querySelector('[data-step="' + step + '"]');
    const fields = Array.from(section.querySelectorAll('input, select, textarea'));
    let firstInvalid = null;
    fields.forEach((field) => {
      if (field.checkValidity()) { clearFieldError(field); return; }
      if (!firstInvalid) firstInvalid = field;
      setFieldError(field, validityMessage(field));
    });
    if (!firstInvalid) return true;
    showError('برای ادامه، موارد مشخص‌شده در فرم را کامل یا اصلاح کنید.');
    focusField(firstInvalid);
    return false;
  };
  const validateAccountPassword = () => {
    if (!accountPassword || !accountPasswordConfirmation) return true;
    accountPasswordConfirmation.setCustomValidity('');
    if (accountPassword.value === accountPasswordConfirmation.value) return true;
    accountPasswordConfirmation.setCustomValidity('تکرار رمز با رمز حساب یکسان نیست.');
    return false;
  };
  root.addEventListener('input', (event) => {
    const field = event.target;
    if (!field || !field.matches || !field.matches('input, select, textarea')) return;
    if (accountPassword && accountPasswordConfirmation && (field === accountPassword || field === accountPasswordConfirmation)) {
      // Correcting either box invalidates the pairing message until the next check.
      accountPasswordConfirmation.setCustomValidity('');
      clearFieldError(accountPassword);
      clearFieldError(accountPasswordConfirmation);
      return;
    }
    clearFieldError(field);
  });
  const fieldValue = (name) => root.querySelector('[data-contact="' + name + '"]').value.trim();
  const buildReview = () => {
    const panel = root.querySelector('[data-review]');
    panel.replaceChildren();
    const rows = [
      ['ساز', selectedOption().textContent.trim()],
      ['نام', fieldValue('full_name')],
      ['ایمیل', fieldValue('email'), 'ltr'],
      ['موبایل', fieldValue('mobile'), 'ltr'],
      ['کشور و شهر', fieldValue('country').toUpperCase() + ' · ' + fieldValue('city')],
      ['منطقهٔ زمانی انتخاب‌شده', timezone.value, 'ltr'],
      ['واتساپ', fieldValue('mobile'), 'ltr']
    ];
    const dl = document.createElement('dl');
    rows.forEach(([label, text, dir]) => {
      const dt = document.createElement('dt');
      const dd = document.createElement('dd');
      dd.textContent = text;
      if (dir) dd.setAttribute('dir', dir);
      dt.textContent = label;
      dl.append(dt, dd);
    });
    const scheduleTitle = document.createElement('h4');
    scheduleTitle.textContent = 'زمان‌ها به ترتیب اولویت';
    const list = document.createElement('ol');
    slots.forEach((slot) => {
      const li = document.createElement('li');
      const state = copy[slot.status];
      li.textContent = selectedDateLabel(slot.local_date) + '، ' + faDigits(slot.local_start_time) + ' (' + state[0] + ')';
      const teacherTime = teacherTimeText(slot);
      if (teacherTime) {
        const note = document.createElement('small');
        note.className = 'dzn-booking__teacher-time';
        note.textContent = teacherTime;
        li.append(note);
      }
      appendQuietHours(slot, li);
      list.append(li);
    });
    panel.append(dl, scheduleTitle, list);
  };
  root.querySelectorAll('[data-next]').forEach((button) => button.addEventListener('click', async () => {
    const next = button.dataset.next;
    if (currentStep() === 'instrument' && !activeInstrument()) {
      showError('ابتدا ساز موردنظر را انتخاب کنید.');
      root.querySelector('[data-instrument-choice]')?.focus();
      return;
    }
    if (currentStep() === 'availability') {
      if (!slots.length) { showError('برای ادامه دست‌کم یک زمان پیشنهادی انتخاب کنید.'); root.querySelector('[data-calendar]')?.focus(); return; }
      if (!timezone.value) { showError('منطقهٔ زمانی را انتخاب کنید.'); timezone.focus(); return; }
    }
    if (currentStep() === 'contact') {
      if (timezoneRefreshPending || availabilityPreviewPending) return;
      if (!validateAccountPassword() || !validateSection('contact')) return;
      if (!await assessSlots()) {
        if (timezoneRefreshPending) return;
        goTo('availability');
        showError(availabilityPreviewFailed ? 'بررسی زمان‌ها انجام نشد. لطفاً دوباره تلاش کنید.' : 'یکی از زمان‌های انتخابی در دسترس نیست. زمان دیگری انتخاب کنید.');
        return;
      }
      buildReview();
    }
    goTo(next);
  }));
  root.querySelector('[data-edit-details]').addEventListener('click', () => goTo('contact'));
  root.querySelectorAll('[data-back]').forEach((button) => button.addEventListener('click', async () => {
    const target = button.dataset.back;
    goTo(target);
    if (target === 'availability' && slots.length) await assessSlots();
  }));
  root.querySelectorAll('[data-progress-target]').forEach((button) => button.addEventListener('click', () => {
    const target = button.dataset.progressTarget;
    const order = ['instrument', 'availability', 'contact'];
    if (order.indexOf(target) <= order.indexOf(currentStep())) goTo(target);
    else if (target === 'availability' && activeInstrument()) goTo(target);
    else if (target === 'contact' && activeInstrument() && slots.length && timezone.value) goTo(target);
  }));
  timezone.addEventListener('change', async () => {
    const requestId = ++timezoneRefreshRequestId;
    timezoneRefreshPending = true;
    invalidateAvailabilityPreview();
    slots.forEach((slot) => { slot.status = null; slot.teacher_times = []; slot.quiet_hours = null; });
    try {
      await refreshAvailabilityGrid();
      if (slots.length) await assessSlots();
      renderTimeOptions();
    } finally {
      if (requestId === timezoneRefreshRequestId) timezoneRefreshPending = false;
    }
  });

  root.querySelector('[data-submit]').addEventListener('click', async (event) => {
    showError('');
    if (submissionPending || !validateAccountPassword() || !validateSection('contact')) return;
    if (!(await confirmIran())) {
      goTo('contact');
      country.focus();
      return;
    }
    submissionPending = true;
    const button = event.currentTarget;
    button.disabled = true;
    button.textContent = 'در حال بررسی زمان‌ها…';
    try {
      if (timezoneRefreshPending) return;
      const availabilityOk = await assessSlots();
      if (!availabilityOk) {
        goTo('availability');
        showError(availabilityPreviewFailed ? 'بررسی زمان‌ها انجام نشد. لطفاً دوباره تلاش کنید.' : 'یکی از زمان‌های انتخابی در دسترس نیست. زمان دیگری را انتخاب کنید.');
        return;
      }
      buildReview();
      button.textContent = 'در حال ثبت درخواست…';
      if (!idempotencyKey) idempotencyKey = window.crypto?.randomUUID?.() || (Date.now() + '-' + Math.random().toString(16).slice(2));
      const payload = {
        requested_instrument_id: Number(instrument.value),
        selected_intro_course_id: Number(selectedOption().dataset.course),
        full_name: fieldValue('full_name'),
        email: fieldValue('email'),
        mobile: fieldValue('mobile'),
        country: fieldValue('country').toUpperCase(),
        city: fieldValue('city'),
        timezone: timezone.value,
        communication_language: 'fa',
        whatsapp_same_as_mobile: true,
        whatsapp_number: fieldValue('mobile'),
        recording_research_consent_accepted: Boolean(root.querySelector('[data-booking-consent]')?.checked),
        privacy_notice_accepted: true,
        privacy_notice_version: dznBooking.privacyVersion,
        adult_self_attested: Boolean(root.querySelector('[data-adult-attested]').checked),
        requested_times: slots.map((slot) => ({ local_date: slot.local_date, local_start_time: slot.local_start_time, timezone: timezone.value }))
      };
      if (accountPassword && accountPasswordConfirmation) {
        payload.account_password = accountPassword.value;
        payload.account_password_confirmation = accountPasswordConfirmation.value;
      }
      const headers = { 'Content-Type': 'application/json', 'Idempotency-Key': idempotencyKey };
      if (dznBooking.csrfToken) headers['X-DZN-Booking-CSRF'] = dznBooking.csrfToken;
      if (dznBooking.restNonce) headers['X-WP-Nonce'] = dznBooking.restNonce;
      const { response, result } = await fetchWithTimeout(apiUrl('delnavazan-platform/v1/booking-requests'), {
        method: 'POST',
        headers,
        body: JSON.stringify(payload)
      }, async (response) => ({ response, result: await response.json() }));
      if (!response.ok || !result.success || !result.request_reference) {
        if (response.status === 400 || result.code === 'student_slot_conflict') idempotencyKey = '';
        const failure = new Error(result.code || 'submission_unavailable');
        failure.payload = result;
        throw failure;
      }
      root.querySelector('[data-reference]').textContent = result.request_reference;
      const successTimes = root.querySelector('[data-success-times]');
      successTimes.replaceChildren();
      slots.forEach((slot, index) => {
        const item = document.createElement('li');
        item.textContent = 'اولویت ' + faDigits(index + 1) + ' · ' + selectedDateLabel(slot.local_date) + '، ساعت ' + slot.local_start_time;
        const teacherTime = teacherTimeText(slot);
        if (teacherTime) {
          const note = document.createElement('small');
          note.className = 'dzn-booking__teacher-time';
          note.textContent = teacherTime;
          item.append(note);
        }
        successTimes.append(item);
      });
      const dashboardLink = root.querySelector('[data-dashboard-link]');
      if (dashboardLink && result.dashboard_url) dashboardLink.href = result.dashboard_url;
      const consentResult = root.querySelector('[data-consent-result]');
      if (consentResult) {
        const status = result.consent_status;
        consentResult.hidden = false;
        consentResult.textContent = status === 'saved'
          ? 'درخواست شما ثبت شد و رضایت‌های انتخاب‌شده نیز ذخیره شدند.'
          : status === 'not_requested'
            ? 'درخواست شما ثبت شد. رضایت اختیاری ضبط و پژوهش ثبت نشده است.'
            : 'درخواست شما ثبت شد، اما ذخیرهٔ کامل رضایت تأیید نشد. برای بررسی و ثبت دوبارهٔ رضایت به پرتال هنرجو بروید.';
      }
      // Meta Pixel Lead conversion only after this authoritative successful booking response.
      // The helper enforces affirmative consent, a fixed Lead payload and one-shot dedupe keyed
      // by the server-issued booking reference; tracking never interrupts the success flow.
      try {
        if (window.dznMetaPixel && typeof window.dznMetaPixel.trackLead === 'function') {
          window.dznMetaPixel.trackLead(result.request_reference);
        }
      } catch (_trackingError) {
        // Consent or tracking failures must never interfere with the booking confirmation.
      }
      goTo('success');
      // Do not redirect automatically: the independent consent outcome must be visible.

    } catch (error) {
      const messages = {
        invalid_request: 'بعضی از اطلاعات فرم معتبر نیست. نام کامل، ایمیل، موبایل، کشور، شهر، منطقهٔ زمانی و زمان‌های پیشنهادی را بررسی کنید و دوباره ارسال کنید.',
        blocked_time: 'زمان انتخاب‌شده طبق سیاست دلنوازان قابل درخواست نیست. زمان دیگری انتخاب کنید.',
        student_slot_conflict: 'این زمان با کلاس یا درخواست دیگری از شما تداخل دارد. زمان دیگری انتخاب کنید.',
        student_instrument_already_enrolled: 'شما در این ساز ثبت‌نام فعال دارید و امکان درخواست کلاس آشنایی دوباره وجود ندارد. برای ادامهٔ کلاس فعلی، از پرتال هنرجو وارد بخش مالی شوید.',
        rate_limited: 'درخواست‌های زیادی در مدت کوتاه ارسال شده است. کمی بعد دوباره تلاش کنید.',
        lead_time_too_short: 'برای رزرو کلاس آشنایی باید دست‌کم ۲۵ ساعت پیش از شروع درخواست ثبت شود. زمان نزدیک‌تری انتخاب کرده‌اید؛ زمان دیگری انتخاب کنید.',
        allocation_busy: 'همین حالا درخواست دیگری در حال ثبت است. اطلاعات این فرم باقی مانده است؛ چند لحظه بعد با همین صفحه دوباره ارسال کنید.',
        teacher_busy: 'همین حالا درخواست دیگری در حال ثبت است. اطلاعات این فرم باقی مانده است؛ چند لحظه بعد با همین صفحه دوباره ارسال کنید.',
        idempotency_conflict: 'برای جلوگیری از ثبت درخواست تکراری، دوباره تلاش نکنید. با دلنوازان تماس بگیرید تا وضعیت درخواست قبلی بررسی شود.',
        csrf_invalid: 'اعتبار فرم منقضی شده است. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.',
        account_password_invalid: 'رمز حساب پذیرفته نشد.',
        account_authentication_failed: 'ساخت یا ورود به حساب انجام نشد. اگر از قبل حساب دارید، باید همان رمز حساب را وارد کنید و رمز باید با تکرارش یکسان باشد. اگر رمز را فراموش کرده‌اید، از پیوند بازیابی رمز استفاده کنید؛ اگر مطمئنید رمز درست است، با پشتیبانی تماس بگیرید.',
        student_identity_conflict: 'این ایمیل از قبل به یک پروندهٔ هنرجو در دلنوازان متصل است. برای جلوگیری از ایجاد پروندهٔ تکراری، لطفاً با پشتیبانی تماس بگیرید تا پروندهٔ موجود بررسی شود.',
        booking_intake_suspended: 'به‌دلیل اختلال گستردهٔ اینترنت در ایران، ثبت درخواست جدید کلاس آشنایی موقتاً متوقف شده است. درخواست‌های ثبت‌شده و فهرست انتظار شما محفوظ می‌ماند؛ لطفاً بعداً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.',
        submission_unavailable: 'سامانه نتوانست ثبت درخواست را تأیید کند. اطلاعات این فرم باقی مانده است؛ همین صفحه را با همین اطلاعات دوباره ارسال کنید.'
      };
      const code = error instanceof Error ? error.message : '';
      const payload = error && error.payload ? error.payload : {};
      const reason = String(payload.reason || '');
      const action = code === 'account_authentication_failed' && payload.login_url
        ? { url: String(payload.login_url), label: 'ورود یا بازیابی رمز' }
        : null;
      if (code === 'account_password_invalid') {
        const passwordMessages = {
          too_short: 'رمز حساب باید دست‌کم ۸ نویسه باشد؛ رمز کوتاه‌تری وارد کرده‌اید.',
          too_long: 'رمز حساب بیش از حد بلند است؛ حداکثر ۴۰۹۶ نویسه مجاز است.',
          mismatch: 'رمز حساب و تکرار آن یکسان نیستند؛ هر دو را یکسان وارد کنید.'
        };
        const detail = passwordMessages[reason] || 'رمز حساب شرایط لازم را ندارد؛ دست‌کم ۸ نویسه و تکرار یکسان لازم است.';
        const field = reason === 'mismatch' ? accountPasswordConfirmation : accountPassword;
        goTo('contact');
        showError(messages[code] + ' ' + detail);
        if (field) { setFieldError(field, detail); focusField(field); }
        return;
      }
      if (code === 'account_authentication_failed') {
        // The email and password live on the contact step; send the student back to the field
        // that needs fixing instead of leaving them on a review screen with no visible remedy.
        goTo('contact');
        showError(messages[code], action);
        focusField(accountPassword || root.querySelector('[data-contact="email"]'));
        return;
      }
      if (code === 'invalid_request') {
        const fieldHint = String(payload.field || '');
        const fieldGuidance = {
          contact: 'نام کامل، ایمیل، موبایل، کشور، شهر و منطقهٔ زمانی را بررسی کنید.',
          mobile: 'شمارهٔ موبایل را با پیش‌شمارهٔ بین‌المللی وارد کنید؛ مثلاً +61 412 345 678.',
          whatsapp: 'شمارهٔ واتساپ باید شمارهٔ موبایل معتبر با پیش‌شمارهٔ بین‌المللی باشد.',
          requested_times: 'زمان‌های پیشنهادی باید در بازهٔ مجاز باشند و با هم تداخل نداشته باشند؛ زمان‌های دیگری انتخاب کنید.',
          instrument: 'دورهٔ انتخابی معتبر نیست؛ ساز را دوباره انتخاب کنید.',
          privacy: 'نسخهٔ سیاست حریم خصوصی صفحه قدیمی است؛ صفحه را تازه‌سازی کنید و درخواست را دوباره ارسال کنید.',
          adult_attestation: 'برای ادامه باید ۱۸ سال یا بیشتر بودن خود را تأیید کنید.',
          request: 'صفحه را تازه‌سازی کنید و دوباره تلاش کنید.'
        };
        const guidance = fieldGuidance[fieldHint];
        if (guidance) {
          goTo(fieldHint === 'instrument' ? 'instrument' : fieldHint === 'requested_times' ? 'availability' : 'contact');
          showError('بعضی از اطلاعات فرم پذیرفته نشد. ' + guidance);
          if (fieldHint === 'mobile' || fieldHint === 'whatsapp') {
            const mobileField = root.querySelector('[data-contact="mobile"]');
            if (mobileField) { setFieldError(mobileField, guidance); focusField(mobileField); }
          }
          return;
        }
      }
      // A time refusal is only fixable on the availability step, not on the review screen.
      const fixStep = { blocked_time: 'availability', student_slot_conflict: 'availability', lead_time_too_short: 'availability' }[code];
      if (fixStep) goTo(fixStep);
      showError(messages[code] || 'پاسخ سامانه دریافت نشد. فرم را نبندید؛ با همین صفحه و همان اطلاعات دوباره تلاش کنید. ارسال مجدد با همان کلید از ثبت تکراری جلوگیری می‌کند.', action);
    } finally {
      submissionPending = false;
      button.disabled = false;
      button.textContent = 'ثبت درخواست کلاس آشنایی';
    }
  });

  renderSlots();
  renderCalendar();
  renderTimeOptions();
})();
