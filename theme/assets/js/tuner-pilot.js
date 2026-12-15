import {
  createPilotModel,
  formatNumericReading,
  formatProgressFa,
  octaveForHz,
} from './tuner/pilot-model.js';
import { TuningSession, LISTENING_STATES } from './tuner/tuning-session.js';
import { CaptureController, CAPTURE_STATES } from './tuner/capture-controller.js';
import { ReferenceTonePlayer } from './tuner/reference-tone.js';
import { analyzeSignal } from './tuner/signal-quality.js';
import { analyzeSpectralPeaks } from './tuner/spectral-check.js';
import { createDetectorAdapter } from './tuner/detector-adapter.js';

const root = document.querySelector('[data-dzn-tuner]');
const config = globalThis.dznTunerPilot || null;

if (root && root.getAttribute('data-tuner-state') === 'approved' && config && config.catalogue) {
  initPilot(root, config);
}

function initPilot(rootEl, cfg) {
  const messages = cfg.messages || {};
  const statusLabels = cfg.statusLabels || {
    not_started: 'شروع نشده',
    tuned: 'کوک شده',
    recheck: 'نیاز به بازبینی',
  };
  const model = createPilotModel(cfg.catalogue);
  const initial = model.snapshot();
  const session = new TuningSession({
    revision: initial.revision,
    nowMs: nowMs(),
  });
  const detector = createDetectorAdapter({ windowSize: cfg.windowSize || 4096 });

  const el = {
    mode: rootEl.querySelector('[data-tuner-mode]'),
    preset: rootEl.querySelector('[data-tuner-preset]'),
    presetMessage: rootEl.querySelector('[data-tuner-preset-message]'),
    noteList: rootEl.querySelector('[data-tuner-note-list]'),
    stage: rootEl.querySelector('[data-tuner-stage]'),
    selectedSummary: rootEl.querySelector('[data-tuner-selected-summary]'),
    targetNote: rootEl.querySelector('[data-tuner-target-note]'),
    reference: rootEl.querySelector('[data-tuner-reference]'),
    listen: rootEl.querySelector('[data-tuner-listen]'),
    listeningStatus: rootEl.querySelector('[data-tuner-listening-status]'),
    direction: rootEl.querySelector('[data-tuner-direction]'),
    progress: rootEl.querySelector('[data-tuner-progress]'),
    recheck: rootEl.querySelector('[data-tuner-recheck]'),
    advancedToggle: rootEl.querySelector('[data-tuner-advanced-toggle]'),
    advancedPanel: rootEl.querySelector('[data-tuner-advanced]'),
    targetHz: rootEl.querySelector('[data-tuner-target-hz]'),
    measuredHz: rootEl.querySelector('[data-tuner-measured-hz]'),
    octave: rootEl.querySelector('[data-tuner-octave]'),
    cents: rootEl.querySelector('[data-tuner-cents]'),
    live: rootEl.querySelector('[data-tuner-live]'),
  };

  let latestFrame = null;
  let referenceGeneration = 0;
  let lastAnnouncement = { key: '', at: -Infinity };
  let lastListeningKey = '';
  let lastProgressAnnouncement = '';
  let capture = null;

  function nowMs() {
    return globalThis.performance && typeof globalThis.performance.now === 'function'
      ? globalThis.performance.now()
      : Date.now();
  }

  function announce(message, key, options = {}) {
    if (!message || !el.live) return;
    const at = nowMs();
    const force = options.force === true;
    if (!force && key === lastAnnouncement.key && at - lastAnnouncement.at < 2000) return;
    if (!force && at - lastAnnouncement.at < 700 && key !== 'tuned' && key !== 'mic_error') return;
    lastAnnouncement = { key, at };
    el.live.textContent = message;
  }

  function setStatusText(text, key) {
    if (el.listeningStatus && key !== lastListeningKey) {
      el.listeningStatus.textContent = text;
      lastListeningKey = key;
    }
  }

  function ensureCapture() {
    if (capture) return capture;
    capture = new CaptureController({
      windowSize: cfg.windowSize || 4096,
      frameCadenceMs: cfg.frameCadenceMs || 50,
      onFrame: handleCaptureFrame,
      onStateChange: handleCaptureState,
      onError: () => {},
    });
    capture.attachLifecycle(globalThis.window, globalThis.document);
    capture.setTargetRevision(session.snapshot().targetRevisionToken);
    return capture;
  }

  const referencePlayer = new ReferenceTonePlayer({
    onStateChange: () => {},
    onError: () => {},
  });
  referencePlayer.attachLifecycle(globalThis.window, globalThis.document);

  function setListenButton(active) {
    if (!el.listen) return;
    el.listen.setAttribute('aria-pressed', active ? 'true' : 'false');
    el.listen.textContent = active ? 'توقف شنیدن' : 'شروع شنیدن';
  }

  function stopReference(reason) {
    referenceGeneration += 1;
    referencePlayer.stop(reason);
  }

  function haltReferenceForChange(reason) {
    stopReference(reason);
    if (session.snapshot().playbackActive) {
      session.setPlaybackActive(false, nowMs());
    }
  }

  function finishReferenceTone(generation) {
    if (generation !== referenceGeneration) return;
    const at = nowMs();
    session.setPlaybackActive(false, at);
    if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    setStatusText(messages.referenceStopped || 'پخش نت مرجع پایان یافت؛ اکنون سیم را دوباره به صدا درآورید.', 'reference_stopped');
    announce(messages.referenceStopped || '', 'reference_stopped', { force: true });
    render();
  }

  function handleReferenceClick() {
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit) {
      announce(messages.presetRequired || 'برای شروع، یک کوک انتخاب کنید.', 'preset_required', { force: true });
      return;
    }
    const generation = ++referenceGeneration;
    const at = nowMs();
    session.setPlaybackActive(true, at);
    latestFrame = null;
    setStatusText(messages.referencePlaying || 'نت مرجع در حال پخش است.', 'reference_playing');
    announce(messages.referencePlaying || '', 'reference_playing', { force: true });
    render();
    referencePlayer.play(snapshot.selectedUnit.targetHz)
      .then(() => finishReferenceTone(generation))
      .catch(() => {
        if (generation !== referenceGeneration) return;
        finishReferenceTone(generation);
        announce(messages.referenceUnavailable || 'پخش نت مرجع در این مرورگر ممکن نیست.', 'reference_unavailable', { force: true });
      });
  }

  function stopCaptureForChange() {
    if (capture) capture.stop('target_changed');
    const wasListening = session.snapshot().state !== LISTENING_STATES.IDLE;
    if (wasListening) session.stopListening();
    setListenButton(false);
    latestFrame = null;
  }

  function handleModeChange() {
    const beforePreset = model.snapshot().selectedPresetId;
    const previousRevision = model.snapshot().selectedRevisionId;
    const result = model.selectMode(el.mode.value);
    haltReferenceForChange('mode_changed');
    if (result.selectedRevisionId !== previousRevision) {
      stopCaptureForChange();
    }
    if (result.presetCleared) {
      stopCaptureForChange();
      setPresetMessage(messages.presetCleared || 'کوک انتخاب‌شده با دستگاه یا آواز جدید سازگار نیست؛ لطفاً یک کوک تازه انتخاب کنید.');
      announce(messages.presetCleared || '', 'preset_cleared', { force: true });
    } else if (beforePreset && result.requiresExplicitPreset) {
      setPresetMessage(messages.presetRequired || 'برای شروع، یک کوک انتخاب کنید.');
    } else {
      setPresetMessage('');
    }
    render();
  }

  function handlePresetChange() {
    const presetId = el.preset.value;
    if (!presetId) return;
    const previousRevision = model.snapshot().selectedRevisionId;
    try {
      model.selectPreset(presetId);
    } catch {
      setPresetMessage(messages.presetRequired || 'برای شروع، یک کوک انتخاب کنید.');
      return;
    }
    const next = model.snapshot();
    const wasListening = capture && capture.isActive();
    haltReferenceForChange('preset_changed');
    setPresetMessage('');
    if (next.selectedRevisionId !== previousRevision) {
      stopCaptureForChange();
      session.replaceRevision(next.revision);
      latestFrame = null;
      if (wasListening) {
        // Audible capture was stopped explicitly on revision change; a fresh
        // start gesture is required, with progress reset for the new revision.
        setStatusText(messages.listeningStopped || 'شنیدن متوقف شد.', 'revision_reset');
      }
    }
    render();
  }

  function handleUnitSelect(unitId) {
    const current = model.snapshot();
    if (current.requiresExplicitPreset) return;
    if (current.selectedUnitId === unitId) return;
    if (referencePlayer.isPlaying() || session.snapshot().playbackActive) {
      haltReferenceForChange('target_changed');
    }
    model.selectUnit(unitId);
    session.selectUnit(unitId, nowMs());
    const token = session.snapshot().targetRevisionToken;
    if (capture) capture.setTargetRevision(token);
    latestFrame = null;
    render();
  }

  async function handleListenClick() {
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit) {
      announce(messages.presetRequired || 'برای شروع، یک کوک انتخاب کنید.', 'preset_required', { force: true });
      return;
    }
    const controller = ensureCapture();
    if (controller.state === CAPTURE_STATES.LISTENING || controller.state === CAPTURE_STATES.REQUESTING_PERMISSION) {
      controller.stop('user');
      return;
    }
    if (controller.state !== CAPTURE_STATES.IDLE) {
      // Explicit user gesture retries a failed/interrupted session.
      controller.stop('retry');
    }
    if (referencePlayer.isPlaying() || session.snapshot().playbackActive) {
      haltReferenceForChange('listen_started');
    }
    setStatusText(messages.micRequesting || 'در حال درخواست دسترسی میکروفون…', 'mic_requesting');
    announce(messages.micRequesting || '', 'mic_requesting', { force: true });
    el.listen.setAttribute('aria-pressed', 'true');
    el.listen.textContent = 'توقف شنیدن';
    const result = await controller.start();
    if (!result || result.ok !== true) {
      setListenButton(false);
      session.stopListening();
      render();
      return;
    }
    session.startListening(nowMs());
    controller.setTargetRevision(session.snapshot().targetRevisionToken);
    setStatusText(messages.listeningStarted || 'شنیدن آغاز شد.', 'listening_started');
    announce(messages.listeningStarted || '', 'listening_started', { force: true });
    render();
  }

  function handleRecheckAll() {
    if (model.snapshot().requiresExplicitPreset) return;
    latestFrame = null;
    session.recheckAll();
    setStatusText(messages.recheckAll || 'همهٔ سیم‌ها برای بازبینی علامت‌گذاری شدند.', 'recheck_all');
    announce(messages.recheckAll || '', 'recheck_all', { force: true });
    render();
  }

  function handleCaptureState({ state, reason }) {
    if (state === CAPTURE_STATES.REQUESTING_PERMISSION) {
      setStatusText(messages.micRequesting || '', 'mic_requesting');
    } else if (state === CAPTURE_STATES.LISTENING) {
      setListenButton(true);
      setStatusText(messages.listeningStarted || '', 'listening_started');
    } else if (state === CAPTURE_STATES.IDLE) {
      setListenButton(false);
      if (reason === 'background' || reason === 'pagehide' || reason === 'freeze') {
        session.stopListening();
        latestFrame = null;
        setStatusText(messages.listeningBackground || '', 'listening_background');
        announce(messages.listeningBackground || '', 'listening_background', { force: true });
      } else if (reason === 'user') {
        session.stopListening();
        latestFrame = null;
        setStatusText(messages.listeningStopped || '', 'listening_stopped');
        announce(messages.listeningStopped || '', 'listening_stopped', { force: true });
      }
      render();
    } else if (state === CAPTURE_STATES.DENIED) {
      failCapture(messages.micDenied, 'mic_denied');
    } else if (state === CAPTURE_STATES.NO_DEVICE) {
      failCapture(messages.micNoDevice, 'mic_no_device');
    } else if (state === CAPTURE_STATES.DEVICE_BUSY) {
      failCapture(messages.micBusy, 'mic_busy');
    } else if (state === CAPTURE_STATES.SUSPENDED) {
      failCapture(messages.micSuspended, 'mic_suspended');
    } else if (state === CAPTURE_STATES.INSECURE_CONTEXT) {
      failCapture(messages.micInsecure, 'mic_insecure');
    } else if (state === CAPTURE_STATES.INTERRUPTED) {
      failCapture(messages.micInterrupted, 'mic_interrupted');
    } else if (state === CAPTURE_STATES.UNAVAILABLE) {
      failCapture(messages.micUnavailable, 'mic_unavailable');
    }
  }

  function failCapture(message, key) {
    session.stopListening();
    setListenButton(false);
    latestFrame = null;
    setStatusText(message || '', key);
    announce(message || '', key, { force: true });
    render();
  }

  function handleCaptureFrame(frame) {
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit || !frame || !(frame.samples instanceof Float32Array)) return;
    const token = session.snapshot().targetRevisionToken;
    if (frame.targetRevision !== token) return;
    if (frame.samples.length !== detector.windowSize) return;

    let signal = analyzeSignal(frame.samples);
    if (signal.ok) {
      const spectral = analyzeSpectralPeaks(frame.samples, frame.sampleRate, snapshot.selectedUnit.targetHz);
      if (spectral.mixed) {
        signal = { ...signal, ok: false, reason: 'mixed' };
      }
    }
    let detectedHz = null;
    let clarity = 0;
    if (signal.ok) {
      const detected = detector.detect(frame.samples, frame.sampleRate);
      detectedHz = detected.hz;
      clarity = detected.clarity;
    }
    const result = session.handleFrame({
      detectedHz,
      clarity,
      timestampMs: frame.timestampMs,
      targetRevision: frame.targetRevision,
      signal,
    });
    latestFrame = {
      unitId: snapshot.selectedUnit.unitId,
      revisionId: snapshot.selectedRevisionId,
      detectedHz,
      clarity,
      deltaCents: typeof result.deltaCents === 'number' ? result.deltaCents : null,
      timestampMs: frame.timestampMs,
    };
    renderFeedback(result, signal);
    render();
  }

  function renderFeedback(result, signal) {
    if (!result) return;
    const discarded = result.discarded || '';
    const state = result.state;
    if (state === LISTENING_STATES.PAUSED || discarded === 'playback_suppressed' || discarded === 'settling' || discarded === 'paused') {
      el.direction.textContent = '';
      return;
    }
    if (discarded === 'weak' || discarded === 'silent' || discarded === 'empty') {
      setStatusText(messages.weakSignal || '', 'weak_signal');
      el.direction.textContent = '';
      announce(messages.weakSignal || '', 'weak_signal');
      return;
    }
    if (discarded === 'clipped') {
      setStatusText(messages.clippedSignal || '', 'clipped_signal');
      el.direction.textContent = '';
      announce(messages.clippedSignal || '', 'clipped_signal');
      return;
    }
    if (discarded === 'mixed') {
      setStatusText(messages.mixedSignal || '', 'mixed_signal');
      el.direction.textContent = '';
      announce(messages.mixedSignal || '', 'mixed_signal');
      return;
    }
    if (discarded === 'octave_ambiguity' || discarded === 'implausible_pitch' || discarded === 'unreliable_pitch' || discarded === 'unstable_pitch') {
      setStatusText(messages.ambiguousPitch || '', 'ambiguous_pitch');
      el.direction.textContent = '';
      announce(messages.ambiguousPitch || '', 'ambiguous_pitch');
      return;
    }
    if (discarded === 'needs_quiet_reset' || discarded === 'quiet_reset' || discarded === 'stabilizing' || discarded === 'stale_target' || discarded === 'not_listening') {
      return;
    }
    if (result.completed) {
      const progress = session.snapshot().progress;
      const progressText = formatProgressFa(progress.tunedCount, progress.total);
      const message = `${messages.tuned || 'سیم انتخاب‌شده کوک شد.'} ${progressText}`.trim();
      setStatusText(message || messages.tuned || '', 'tuned');
      el.direction.textContent = '';
      announce(message || messages.tuned || '', `tuned:${latestFrame ? latestFrame.unitId : ''}:${progress.tunedCount}`, { force: true });
      return;
    }
    if (state === LISTENING_STATES.BELOW || state === LISTENING_STATES.ABOVE) {
      const message = state === LISTENING_STATES.BELOW
        ? (messages.belowTarget || '')
        : (messages.aboveTarget || '');
      el.direction.textContent = message;
      setStatusText(message, state);
      announce(message, state);
      return;
    }
    if (state === LISTENING_STATES.IN_TOLERANCE) {
      const message = messages.inTolerance || '';
      el.direction.textContent = '';
      setStatusText(message, 'in_tolerance');
      announce(message, 'in_tolerance');
      return;
    }
    if (state === LISTENING_STATES.UNRELIABLE) {
      const message = messages.noStablePitch || '';
      el.direction.textContent = '';
      setStatusText(message, 'unreliable');
      announce(message, 'unreliable');
    }
  }

  function setPresetMessage(message) {
    if (el.presetMessage) el.presetMessage.textContent = message || '';
  }

  function rebuildPresetOptions(snapshot) {
    if (!el.preset) return;
    const options = [];
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.disabled = true;
    placeholder.textContent = 'انتخاب کوک';
    if (snapshot.requiresExplicitPreset) placeholder.selected = true;
    options.push(placeholder);
    for (const preset of snapshot.presets) {
      const option = document.createElement('option');
      option.value = preset.presetId;
      option.textContent = preset.nameFa;
      if (preset.presetId === snapshot.selectedPresetId) option.selected = true;
      options.push(option);
    }
    el.preset.replaceChildren(...options);
    el.preset.value = snapshot.selectedPresetId || '';
  }

  function rebuildNotes(snapshot) {
    if (!el.noteList) return;
    const rows = snapshot.units.map((unit) => {
      const row = document.createElement('li');
      row.className = 'dzn-tuner__note-row';
      row.setAttribute('data-tuner-note-unit', unit.unitId);
      const note = document.createElement('span');
      note.className = 'dzn-tuner__note-label';
      note.textContent = unit.noteLabelFa;
      const label = document.createElement('span');
      label.className = 'dzn-tuner__unit-label';
      label.textContent = unit.displayLabel;
      row.append(note, label);
      return row;
    });
    if (rows.length === 0) {
      const row = document.createElement('li');
      row.className = 'dzn-tuner__note-row';
      row.textContent = 'برای مشاهدهٔ نت‌های هدف، یک کوک انتخاب کنید.';
      rows.push(row);
    }
    el.noteList.replaceChildren(...rows);
  }

  function render() {
    const snapshot = model.snapshot();
    const sessionSnapshot = session.snapshot();
    if (el.mode) el.mode.value = snapshot.selectedModeId;
    rebuildPresetOptions(snapshot);
    rebuildNotes(snapshot);

    const selectedId = snapshot.selectedUnitId;
    for (const node of rootEl.querySelectorAll('[data-tuner-select]')) {
      const unitId = node.getAttribute('data-tuner-select');
      const selected = unitId === selectedId;
      node.classList.toggle('is-selected', selected);
      node.setAttribute('aria-pressed', selected ? 'true' : 'false');
    }

    const selectedUnit = snapshot.selectedUnit;
    if (el.selectedSummary) {
      el.selectedSummary.textContent = selectedUnit
        ? `${selectedUnit.displayLabel} — ${selectedUnit.noteLabelFa}`
        : 'کوکی انتخاب نشده است.';
    }
    if (el.targetNote) {
      el.targetNote.textContent = selectedUnit ? selectedUnit.noteLabelFa : '—';
    }
    const noPreset = !selectedUnit || snapshot.requiresExplicitPreset;
    if (el.listen) el.listen.disabled = noPreset;
    if (el.reference) el.reference.disabled = noPreset;
    if (el.recheck) el.recheck.disabled = noPreset;

    if (el.targetHz) {
      el.targetHz.textContent = selectedUnit ? formatNumericReading(selectedUnit.targetHz, 2) : '—';
    }
    const frameForUnit = latestFrame && selectedUnit && latestFrame.unitId === selectedUnit.unitId
      && latestFrame.revisionId === snapshot.selectedRevisionId
      ? latestFrame
      : null;
    if (el.measuredHz) {
      el.measuredHz.textContent = frameForUnit && typeof frameForUnit.detectedHz === 'number'
        ? formatNumericReading(frameForUnit.detectedHz, 2)
        : '—';
    }
    if (el.octave) {
      el.octave.textContent = frameForUnit && typeof frameForUnit.detectedHz === 'number'
        ? octaveForHz(frameForUnit.detectedHz)
        : '—';
    }
    if (el.cents) {
      if (frameForUnit && typeof frameForUnit.deltaCents === 'number') {
        const sign = frameForUnit.deltaCents > 0 ? '+' : '';
        el.cents.textContent = `${sign}${formatNumericReading(frameForUnit.deltaCents, 1)}`;
      } else {
        el.cents.textContent = '—';
      }
    }

    const statusByUnit = new Map();
    let tunedCount = 0;
    for (const unit of sessionSnapshot.progress.units) {
      statusByUnit.set(unit.unitId, unit.status);
      if (unit.status === 'tuned') tunedCount += 1;
    }
    const total = snapshot.units.length || snapshot.instrument.stringCount || 4;
    const progressText = formatProgressFa(tunedCount, total);
    if (el.progress) el.progress.textContent = progressText;
    for (const button of rootEl.querySelectorAll('[data-tuner-unit-button]')) {
      const status = button.querySelector('[data-tuner-unit-status]');
      if (!status) continue;
      const unitId = button.getAttribute('data-unit-id');
      const unitStatus = statusByUnit.get(unitId) || 'not_started';
      status.textContent = statusLabels[unitStatus] || statusLabels.not_started || '';
      button.setAttribute('data-unit-status', unitStatus);
    }
    if (progressText !== lastProgressAnnouncement) lastProgressAnnouncement = progressText;

    if (capture && (capture.state === CAPTURE_STATES.LISTENING || capture.state === CAPTURE_STATES.REQUESTING_PERMISSION)) {
      setListenButton(true);
    } else {
      setListenButton(false);
    }
  }

  // Events: controls
  el.mode?.addEventListener('change', handleModeChange);
  el.preset?.addEventListener('change', handlePresetChange);
  el.reference?.addEventListener('click', handleReferenceClick);
  el.listen?.addEventListener('click', handleListenClick);
  el.recheck?.addEventListener('click', handleRecheckAll);
  el.advancedToggle?.addEventListener('click', () => {
    if (!el.advancedPanel) return;
    const expanded = el.advancedToggle.getAttribute('aria-expanded') === 'true';
    el.advancedToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
    el.advancedPanel.hidden = expanded;
  });

  for (const node of rootEl.querySelectorAll('[data-tuner-select]')) {
    node.addEventListener('click', () => handleUnitSelect(node.getAttribute('data-tuner-select')));
    if (node.tagName !== 'BUTTON') {
      node.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          handleUnitSelect(node.getAttribute('data-tuner-select'));
        }
      });
    }
  }

  // Route/app exit: stop every audio resource cleanly.
  globalThis.addEventListener('pagehide', () => {
    referenceGeneration += 1;
    referencePlayer.stop('pagehide');
    if (capture) capture.stop('pagehide');
    if (session.snapshot().playbackActive) session.setPlaybackActive(false, nowMs());
    session.stopListening();
    setListenButton(false);
  });

  render();
}
