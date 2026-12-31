/**
 * Instrument-aware Teacher availability planner.
 *
 * Compact weekly editor with directly editable 24-hour HH:MM fields. Every
 * availability period is an independent row with a stable identifier; adding,
 * editing or removing one row never mutates another row. Validation runs when
 * the form is saved, and invalid entries are preserved for correction.
 */
(function () {
	'use strict';

	var WEEK_ORDER = [6, 7, 1, 2, 3, 4, 5];
	var DAY_NAMES = { 1: 'دوشنبه', 2: 'سه‌شنبه', 3: 'چهارشنبه', 4: 'پنجشنبه', 5: 'جمعه', 6: 'شنبه', 7: 'یکشنبه' };
	var FA_DIGITS = '۰۱۲۳۴۵۶۷۸۹';

	function fa(value) {
		return String(value).replace(/[0-9]/g, function (digit) { return FA_DIGITS[Number(digit)]; }).replace(/\./g, '٫');
	}

	function num(value) {
		var text = Number(value || 0).toFixed(1);
		return fa(text.replace(/\.0$/, ''));
	}

	function trimText(value) {
		return String(value === null || value === undefined ? '' : value).trim();
	}

	function clock(m) {
		if (m >= 1440) return '24:00';
		var h = Math.floor(m / 60);
		var mm = m % 60;
		return String(h).padStart(2, '0') + ':' + String(mm).padStart(2, '0');
	}

	function displayClock(value) {
		var text = trimText(value);
		if (text === '24:00' || text === '24:00:00') return '24:00';
		var match = text.match(/^([01][0-9]|2[0-3]):([0-5][0-9])/);
		if (!match) return text;
		return match[1] + ':' + match[2];
	}

	function parseTime(value, isEnd) {
		var text = trimText(value);
		if (isEnd && text === '24:00') return 1440;
		var match = text.match(/^([01][0-9]|2[0-3]):([0-5][0-9])$/);
		if (!match) return null;
		return Number(match[1]) * 60 + Number(match[2]);
	}

	function mergeIntervals(intervals) {
		var sorted = intervals.slice().sort(function (a, b) { return a.start - b.start || a.end - b.end; });
		var merged = [];
		sorted.forEach(function (interval) {
			var last = merged[merged.length - 1];
			if (last && interval.start <= last.end) last.end = Math.max(last.end, interval.end);
			else merged.push({ start: interval.start, end: interval.end });
		});
		return merged;
	}

	function totalMinutes(intervals) {
		return mergeIntervals(intervals).reduce(function (sum, interval) { return sum + interval.end - interval.start; }, 0);
	}

	document.querySelectorAll('[data-dzn-planner-root]').forEach(function (root) {
		var dataNode = root.querySelector('[data-dzn-planner-data]');
		if (!dataNode) return;
		var data;
		try { data = JSON.parse(dataNode.textContent || '{}'); } catch (error) { return; }
		var instruments = data.instruments || {};
		var ids = Object.keys(instruments).map(Number);
		if (!ids.length) return;

		var state = {
			instrument: Number(data.selected) || ids[0],
			day: 6,
			schedules: {},
			dirty: {},
			nextId: 1
		};
		if (ids.indexOf(state.instrument) === -1) state.instrument = ids[0];

		function row(start, end, ruleState) {
			return { id: state.nextId++, start: displayClock(start || ''), end: displayClock(end || ''), state: ruleState === 'requestable' ? 'requestable' : 'preferred' };
		}

		ids.forEach(function (id) {
			var schedule = {};
			WEEK_ORDER.forEach(function (weekday) { schedule[weekday] = []; });
			var days = (instruments[id] && instruments[id].days) || {};
			Object.keys(days).forEach(function (weekday) {
				var rows = [];
				(days[weekday] || []).forEach(function (range) {
					var start = parseTime(range && range.start, false);
					var end = parseTime(range && range.end, true);
					if (start === null || end === null || end <= start) return;
					rows.push(row(clock(start), clock(end), range && range.state));
				});
				schedule[Number(weekday)] = rows;
			});
			state.schedules[id] = schedule;
		});
		WEEK_ORDER.some(function (weekday) {
			if (state.schedules[state.instrument][weekday].length) { state.day = weekday; return true; }
			return false;
		});

		var rangesBox = root.querySelector('[data-dzn-ap-ranges]');
		var dayTitle = root.querySelector('[data-dzn-ap-day-title]');
		var status = root.querySelector('[data-dzn-ap-status]');
		var unsaved = root.querySelector('[data-dzn-ap-unsaved]');
		var form = root.querySelector('[data-dzn-ap-form]');
		var rangesField = root.querySelector('[data-dzn-ap-ranges-field]');
		var readyField = root.querySelector('[data-dzn-ap-ready-field]');
		var copyForm = root.querySelector('[data-dzn-ap-copy-form]');
		var allowUnload = false;
		var initialized = false;
		var instrumentField = root.querySelector('[data-dzn-ap-instrument-field]');
		var emptyInstrumentField = root.querySelector('[data-dzn-ap-empty-instrument-field]');
		var copyInstrumentField = root.querySelector('[data-dzn-ap-copy-instrument-field]');
		var emptyForm = root.querySelector('[data-dzn-ap-empty-form]');
		var labels = data.labels || {};
		var days = labels.days || DAY_NAMES;
		var golden = data.golden || {};
		var intake = Number(data.intake || 0);
		var goldenPolicyTimezone = String(data.golden_policy_timezone || '');

		function activeSchedule() {
			return state.schedules[state.instrument][state.day];
		}

		function setStatus(message, error) {
			if (!status) return;
			status.textContent = message || '';
			status.classList.toggle('is-error', !!error);
		}

		function anyDirty() {
			return ids.some(function (id) { return !!state.dirty[id]; });
		}

		function updateUnsaved() {
			if (unsaved) unsaved.hidden = !anyDirty();
		}

		function markDirty() {
			allowUnload = false;
			state.dirty[state.instrument] = true;
			updateUnsaved();
		}

		function buildRanges(validate) {
			var ranges = [];
			var validByDay = {};
			var validationOrder = [state.day].concat(WEEK_ORDER.filter(function (day) { return day !== state.day; }));
			var checkDays = validate ? validationOrder : WEEK_ORDER;
			for (var orderIndex = 0; orderIndex < checkDays.length; orderIndex++) {
				var weekday = checkDays[orderIndex];
				var rows = state.schedules[state.instrument][weekday] || [];
				validByDay[weekday] = [];
				for (var index = 0; index < rows.length; index++) {
					var entry = rows[index];
					var startText = trimText(entry.start);
					var endText = trimText(entry.end);
					var dayName = days[weekday] || DAY_NAMES[weekday] || String(weekday);
					if (startText === '' || endText === '') {
						if (!validate) continue;
						return { ok: false, weekday: weekday, message: 'ساعت شروع و پایان بازهٔ ' + fa(index + 1) + ' در روز ' + dayName + ' را کامل وارد کنید.', rowId: entry.id, field: startText === '' ? 'start' : 'end' };
					}
					var start = parseTime(startText, false);
					var end = parseTime(endText, true);
					if (start === null) {
						if (!validate) continue;
						return { ok: false, weekday: weekday, message: 'ساعت شروع بازهٔ ' + fa(index + 1) + ' در روز ' + dayName + ' معتبر نیست؛ به شکل ۲۴ساعتهٔ HH:MM وارد کنید (مثلاً 09:30).', rowId: entry.id, field: 'start' };
					}
					if (end === null) {
						if (!validate) continue;
						return { ok: false, weekday: weekday, message: 'ساعت پایان بازهٔ ' + fa(index + 1) + ' در روز ' + dayName + ' معتبر نیست؛ به شکل ۲۴ساعتهٔ HH:MM وارد کنید (مثلاً 12:00 یا 24:00).', rowId: entry.id, field: 'end' };
					}
					if (start % 15 !== 0 || end % 15 !== 0) {
						if (!validate) continue;
						var misalignedField = start % 15 !== 0 ? 'start' : 'end';
						return { ok: false, weekday: weekday, message: 'ساعت‌های بازهٔ ' + fa(index + 1) + ' در روز ' + dayName + ' باید به مضرب ۱۵ دقیقه باشند (مثلاً 09:15).', rowId: entry.id, field: misalignedField };
					}
					if (end <= start) {
						if (!validate) continue;
						return { ok: false, weekday: weekday, message: 'ساعت پایان بازهٔ ' + fa(index + 1) + ' در روز ' + dayName + ' باید بعد از ساعت شروع باشد؛ برای پایان روز 24:00 بگذارید.', rowId: entry.id, field: 'end' };
					}
					var interval = { weekday: weekday, start: start, end: end, row: index + 1, id: entry.id };
					ranges.push({ weekday: weekday, start: clock(start), end: clock(end), state: entry.state === 'requestable' ? 'requestable' : 'preferred', _start: start, _end: end, _row: index + 1 });
					validByDay[weekday].push(interval);
				}
			}
			if (validate) {
				for (var dayIndex = 0; dayIndex < validationOrder.length; dayIndex++) {
					var day = validationOrder[dayIndex];
					var list = validByDay[day];
					for (var a = 0; a < list.length; a++) {
						for (var b = a + 1; b < list.length; b++) {
							if (list[a].start < list[b].end && list[b].start < list[a].end) {
								return { ok: false, weekday: day, message: 'بازهٔ ' + fa(list[b].row) + ' با بازهٔ ' + fa(list[a].row) + ' در روز ' + (days[day] || DAY_NAMES[day]) + ' هم‌پوشانی دارد؛ زمان‌ها را اصلاح کنید.', rowId: list[b].id, field: 'start' };
							}
						}
					}
				}
			}
			ranges.sort(function (a, b) { return a.weekday - b.weekday || a.start.localeCompare(b.start) || a.end.localeCompare(b.end); });
			return { ok: true, ranges: ranges.map(function (entry) { return { weekday: entry.weekday, start: entry.start, end: entry.end, state: entry.state }; }) };
		}

		function setFieldInvalid(rowId, field) {
			if (!rangesBox) return;
			rangesBox.querySelectorAll('.dzn-ap__range').forEach(function (rowNode) {
				if (String(rowNode.getAttribute('data-row-id')) !== String(rowId)) return;
				rowNode.querySelectorAll('[data-dzn-ap-time]').forEach(function (input) {
					if (!field || input.getAttribute('data-dzn-ap-time') === field) {
						input.setAttribute('aria-invalid', 'true');
						if (typeof input.focus === 'function') input.focus();
					}
				});
			});
		}

		function syncFields() {
			if (instrumentField) instrumentField.value = String(state.instrument);
			if (emptyInstrumentField) emptyInstrumentField.value = String(state.instrument);
			if (copyInstrumentField) copyInstrumentField.value = String(state.instrument);
			if (rangesField) rangesField.value = JSON.stringify(buildRanges(false).ranges || []);
		}

		function updateOverview() {
			var union = {};
			WEEK_ORDER.forEach(function (weekday) { union[weekday] = []; });
			ids.forEach(function (id) {
				WEEK_ORDER.forEach(function (weekday) {
					(state.schedules[id][weekday] || []).forEach(function (entry) {
						var start = parseTime(entry.start, false);
						var end = parseTime(entry.end, true);
						if (start !== null && end !== null && end > start) union[weekday].push({ start: start, end: end });
					});
				});
			});
			var allocated = 0;
			var goldenMinutes = 0;
			WEEK_ORDER.forEach(function (weekday) {
				var merged = mergeIntervals(union[weekday]);
				allocated += totalMinutes(merged);
				var windows = [];
				(golden[weekday] || []).forEach(function (range) {
					var start = parseTime(range && range.start, false);
					var end = parseTime(range && range.end, true);
					if (start !== null && end !== null && end > start) windows.push({ start: start, end: end });
				});
				mergeIntervals(merged).forEach(function (a) {
					mergeIntervals(windows).forEach(function (b) {
						var start = Math.max(a.start, b.start);
						var end = Math.min(a.end, b.end);
						if (end > start) goldenMinutes += end - start;
					});
				});
			});
			var available = Math.max(0, allocated - intake);
			var allocatedNode = root.querySelector('[data-dzn-ap-metric="allocated"]');
			var availableNode = root.querySelector('[data-dzn-ap-metric="available"]');
			var goldenNode = root.querySelector('[data-dzn-ap-metric="golden"]');
			if (allocatedNode) allocatedNode.textContent = num(allocated / 60);
			if (availableNode) availableNode.textContent = num(available / 60);
			if (goldenNode) goldenNode.textContent = num(goldenMinutes / 60);
			var intakeNode = root.querySelector('[data-dzn-ap-intake]');
			if (intakeNode) intakeNode.textContent = num(intake / 60);
			WEEK_ORDER.forEach(function (weekday) {
				var minutes = 0;
				(state.schedules[state.instrument][weekday] || []).forEach(function (entry) {
					var start = parseTime(entry.start, false);
					var end = parseTime(entry.end, true);
					if (start !== null && end !== null && end > start) minutes += end - start;
				});
				var node = root.querySelector('[data-dzn-ap-day-total="' + weekday + '"]');
				if (!node) return;
				node.textContent = minutes > 0 ? num(minutes / 60) + ' س' : '—';
				var dayButton = node.closest('[data-dzn-ap-day]');
				if (dayButton) dayButton.classList.toggle('has-hours', minutes > 0);
			});
		}

		function updateGoldenNote() {
			var node = root.querySelector('[data-dzn-ap-golden-note]');
			if (!node) return;
			var bands = golden[state.day] || [];
			if (!bands.length) {
				node.textContent = 'برای این روز ساعت طلایی تنظیم نشده است.';
				return;
			}
			var text = 'ساعت طلایی این روز به وقت محلی شما: ' + bands.map(function (band) { return band.start + '–' + band.end; }).join('، ');
			if (goldenPolicyTimezone && data.timezone && goldenPolicyTimezone !== data.timezone) {
				text += ' · تنظیم مدیریت به وقت ' + goldenPolicyTimezone;
			}
			if (data.golden_configured === false) {
				text += ' · تنظیمات مدیریت هنوز اعمال نشده است.';
			}
			node.textContent = text;
		}

		function makeTimeInput(value, label, kind) {
			var input = document.createElement('input');
			input.type = 'text';
			input.className = 'dzn-ap__time';
			input.setAttribute('data-dzn-ap-time', kind);
			input.setAttribute('inputmode', 'text');
			input.setAttribute('autocomplete', 'off');
			input.setAttribute('autocapitalize', 'off');
			input.setAttribute('spellcheck', 'false');
			input.setAttribute('dir', 'ltr');
			input.setAttribute('lang', 'en-GB');
			input.setAttribute('maxlength', '5');
			input.setAttribute('placeholder', 'HH:MM');
			input.setAttribute('aria-label', label);
			input.value = value || '';
			return input;
		}

		function focusRow(rowId, field) {
			if (!rangesBox) return;
			rangesBox.querySelectorAll('.dzn-ap__range').forEach(function (rowNode) {
				if (String(rowNode.getAttribute('data-row-id')) !== String(rowId)) return;
				var selector = field ? '[data-dzn-ap-time="' + field + '"]' : '[data-dzn-ap-time]';
				var target = rowNode.querySelector(selector);
				if (target && typeof target.focus === 'function') target.focus();
			});
		}

		function renderRanges() {
			if (!rangesBox) return;
			rangesBox.replaceChildren();
			var schedule = activeSchedule();
			if (!schedule.length) {
				var empty = document.createElement('p');
				empty.className = 'dzn-ap__empty';
				empty.textContent = 'هنوز بازه‌ای برای این روز ثبت نشده است. برای شروع، روی «افزودن بازهٔ زمانی» کلیک کنید.';
				rangesBox.appendChild(empty);
				return;
			}
			var dayName = days[state.day] || DAY_NAMES[state.day] || '';
			schedule.forEach(function (entry, index) {
				var rowNode = document.createElement('div');
				rowNode.className = 'dzn-ap__range';
				rowNode.setAttribute('data-row-id', String(entry.id));
				var title = document.createElement('span');
				title.className = 'dzn-ap__row-label';
				title.textContent = 'بازهٔ ' + fa(index + 1);
				var startLabel = document.createElement('label');
				startLabel.className = 'dzn-ap__field';
				var startCaption = document.createElement('span');
				startCaption.textContent = 'ساعت شروع';
				var startInput = makeTimeInput(entry.start, 'ساعت شروع بازهٔ ' + fa(index + 1) + ' روز ' + dayName, 'start');
				startLabel.append(startCaption, startInput);
				var endLabel = document.createElement('label');
				endLabel.className = 'dzn-ap__field';
				var endCaption = document.createElement('span');
				endCaption.textContent = 'ساعت پایان';
				var endInput = makeTimeInput(entry.end, 'ساعت پایان بازهٔ ' + fa(index + 1) + ' روز ' + dayName, 'end');
				endLabel.append(endCaption, endInput);
				var remove = document.createElement('button');
				remove.type = 'button';
				remove.className = 'dzn-ap__remove';
				remove.textContent = 'حذف بازه';
				remove.setAttribute('aria-label', 'حذف بازهٔ ' + fa(index + 1) + ' روز ' + dayName);
				startInput.addEventListener('input', function () {
					entry.start = startInput.value;
					startInput.removeAttribute('aria-invalid');
					markDirty();
					setStatus('');
					updateOverview();
					syncFields();
				});
				endInput.addEventListener('input', function () {
					entry.end = endInput.value;
					endInput.removeAttribute('aria-invalid');
					markDirty();
					setStatus('');
					updateOverview();
					syncFields();
				});
				remove.addEventListener('click', function () {
					var targetId = entry.id;
					state.schedules[state.instrument][state.day] = activeSchedule().filter(function (item) { return item.id !== targetId; });
					markDirty();
					setStatus('');
					renderRanges();
					updateOverview();
					syncFields();
				});
				rowNode.append(title, startLabel, endLabel, remove);
				rangesBox.appendChild(rowNode);
			});
		}

		function setDay(weekday) {
			state.day = Number(weekday);
			root.querySelectorAll('[data-dzn-ap-day]').forEach(function (button) {
				var active = Number(button.getAttribute('data-dzn-ap-day')) === state.day;
				button.classList.toggle('is-active', active);
				button.setAttribute('aria-selected', active ? 'true' : 'false');
			});
			if (dayTitle) dayTitle.textContent = days[state.day] || '';
			updateGoldenNote();
			renderRanges();
			updateOverview();
			setStatus('');
		}

		function setInstrument(id) {
			state.instrument = Number(id);
			root.querySelectorAll('[data-dzn-ap-instrument]').forEach(function (button) {
				var active = Number(button.getAttribute('data-dzn-ap-instrument')) === state.instrument;
				button.classList.toggle('is-active', active);
				button.setAttribute('aria-selected', active ? 'true' : 'false');
			});
			syncFields();
			updateGoldenNote();
			renderRanges();
			updateOverview();
			setStatus('');
		}

		root.querySelectorAll('[data-dzn-ap-day]').forEach(function (button) {
			button.addEventListener('click', function () { setDay(button.getAttribute('data-dzn-ap-day')); });
		});
		root.querySelectorAll('[data-dzn-ap-instrument]').forEach(function (button) {
			button.addEventListener('click', function () { setInstrument(button.getAttribute('data-dzn-ap-instrument')); });
		});

		var addButton = root.querySelector('[data-dzn-ap-add]');
		if (addButton) addButton.addEventListener('click', function () {
			var entry = row('', '');
			activeSchedule().push(entry);
			markDirty();
			setStatus('');
			renderRanges();
			updateOverview();
			syncFields();
			focusRow(entry.id, 'start');
		});

		var clearButton = root.querySelector('[data-dzn-ap-clear-day]');
		if (clearButton) clearButton.addEventListener('click', function () {
			state.schedules[state.instrument][state.day] = [];
			markDirty();
			setStatus('');
			renderRanges();
			updateOverview();
			syncFields();
		});

		if (form) form.addEventListener('submit', function (event) {
			if (!initialized) { event.preventDefault(); return; }
			var result = buildRanges(true);
			if (!result.ok) {
				event.preventDefault();
				if (rangesBox) rangesBox.querySelectorAll('[data-dzn-ap-time]').forEach(function (input) { input.removeAttribute('aria-invalid'); });
				if (result.weekday && result.weekday !== state.day) setDay(result.weekday);
				setStatus(result.message, true);
				setFieldInvalid(result.rowId, result.field);
				return;
			}
			var otherDirty = ids.some(function (id) { return Number(id) !== state.instrument && !!state.dirty[id]; });
			if (otherDirty && !window.confirm('در ساز دیگری تغییرات ذخیره‌نشده دارید. با ذخیرهٔ این ساز، آن تغییرات از بین می‌روند. ادامه می‌دهید؟')) {
				event.preventDefault();
				setStatus('نخست تغییرات ساز دیگر را ذخیره کنید یا ذخیرهٔ این ساز را لغو کنید.', true);
				return;
			}
			if (rangesField) rangesField.value = JSON.stringify(result.ranges);
			if (instrumentField) instrumentField.value = String(state.instrument);
			if (readyField) readyField.value = '1';
			if (rangesBox) rangesBox.querySelectorAll('[data-dzn-ap-time]').forEach(function (input) { input.removeAttribute('aria-invalid'); });
			state.dirty = {};
			allowUnload = true;
			updateUnsaved();
		});
		if (emptyForm) emptyForm.addEventListener('submit', function (event) {
			if (!initialized) { event.preventDefault(); return; }
			if (!window.confirm('همهٔ بازه‌های این ساز حذف و «بدون زمان» ذخیره شود؟')) { event.preventDefault(); return; }
			var otherDirtyEmpty = ids.some(function (id) { return Number(id) !== state.instrument && !!state.dirty[id]; });
			if (otherDirtyEmpty && !window.confirm('در ساز دیگری تغییرات ذخیره‌نشده دارید. ادامه می‌دهید؟')) { event.preventDefault(); return; }
			syncFields();
			state.dirty = {};
			allowUnload = true;
			updateUnsaved();
		});
		if (copyForm) copyForm.addEventListener('submit', function (event) {
			if (!initialized) { event.preventDefault(); return; }
			if (!window.confirm('برنامهٔ ساز انتخاب‌شده روی همهٔ سازهای دیگر کپی می‌شود، برنامهٔ فعلی آن‌ها جایگزین خواهد شد و هر تغییر ذخیره‌نشده در ویرایشگر از بین می‌رود. ادامه می‌دهید؟')) { event.preventDefault(); return; }
			state.dirty = {};
			allowUnload = true;
			updateUnsaved();
		});
		window.addEventListener('beforeunload', function (event) {
			if (allowUnload || !anyDirty()) return;
			event.preventDefault();
			event.returnValue = '';
		});

		if (readyField) readyField.value = '0';
		syncFields();
		setDay(state.day);
		setInstrument(state.instrument);
		updateGoldenNote();
		renderRanges();
		updateOverview();
		syncFields();
		updateUnsaved();
		initialized = true;
		if (readyField) readyField.value = '1';
	});
})();
