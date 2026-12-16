import {
  createPilotModel,
  formatNumericReading,
  formatProgressFa,
  octaveForHz,
} from './tuner/pilot-model.js';
import { TuningSession, LISTENING_STATES } from './tuner/tuning-session.js';
import { CaptureController, CAPTURE_STATES } from './tuner/capture-controller.js';
import { ReferenceTonePlayer } from './tuner/reference-tone.js';
import { createDetectorAdapter } from './tuner/detector-adapter.js';
import { createFrameAnalyzer } from './tuner/frame-analyzer.js';

const root = document.querySelector('[data-dzn-tuner]');
const config = globalThis.dznTunerPilot || null;
const PERSIAN_INDEX_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
const IDLE_STATUS = 'یک سیم انتخاب کنید و «شروع شنیدن» را بزنید.';

if (root && root.getAttribute('data-tuner-state') === 'approved' && config && config.catalogue) {
  initPilot(root, config);
}

function persianIndex(number) {
  const value = Number(number);
  if (!Number.isInteger(value) || value < 0 || value > 9) return String(number);
  return PERSIAN_INDEX_DIGITS[value];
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
  const windowSize = cfg.windowSize || 4096;
  const session = new TuningSession({
    revision: initial.revision,
    nowMs: nowMs(),
  });
  const detector = createDetectorAdapter({ windowSize });
  const analyzer = createFrameAnalyzer({ detector, windowSize });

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
    meter: rootEl.querySelector('[data-tuner-meter]'),
    progress: rootEl.querySelector('[data-tuner-progress]'),
    completion: rootEl.querySelector('[data-tuner-completion]'),
    recheck: rootEl.querySelector('[data-tuner-recheck]'),
    advancedToggle: rootEl.querySelector('[data-tuner-advanced-toggle]'),
    advancedPanel: rootEl.querySelector('[data-tuner-advanced]'),
    targetHz: rootEl.querySelector('[data-tuner-target-hz]'),
    measuredHz: rootEl.querySelector('[data-tuner-measured-hz]'),
    octave: rootEl.querySelector('[data-tuner-octave]'),
    cents: rootEl.querySelector('[data-tuner-cents]'),
    live: rootEl.querySelector('[data-tuner-live]'),
  };

  const variantUnits = initial.units.map((unit, index) => ({
    unitId: unit.unitId,
    pegId: unit.pegId,
    displayLabel: unit.displayLabel,
    index,
  }));
  const variantUnitById = new Map(variantUnits.map((unit) => [unit.unitId, unit]));

  let latestFrame = null;
  let referenceGeneration = 0;
  let listenGeneration = 0;
  let listenIntent = false;
  let capture = null;
  let lastAnnouncement = { key: '', at: -Infinity };
  let lastStatusKey = '';
  let lastStatusText = '';
  let lastPresetOptionsSignature = null;
  let lastStaticKey = null;
  let lastProgressAnnouncement = '';
  let lastUnitAriaKey = '';
  let completionVisible = false;

  function nowMs() {
    return globalThis.performance && typeof globalThis.performance.now === 'function'
      ? globalThis.performance.now()
      : Date.now();
  }

  function message(key, fallback) {
    const value = messages[key];
    return typeof value === 'string' && value !== '' ? value : (fallback || '');
  }

  function announce(text, key, options = {}) {
    if (!text || !el.live) return;
    const at = nowMs();
    const force = options.force === true;
    if (!force && key === lastAnnouncement.key && at - lastAnnouncement.at < 2000) return;
    if (!force && at - lastAnnouncement.at < 700 && key !== 'tuned' && key !== 'mic_error') return;
    lastAnnouncement = { key, at };
    el.live.textContent = text;
  }

  function setStatusText(text, key) {
    const value = text || '';
    const normalizedKey = key || value;
    if (el.listeningStatus && (normalizedKey !== lastStatusKey || value !== lastStatusText)) {
      el.listeningStatus.textContent = value;
      lastStatusKey = normalizedKey;
      lastStatusText = value;
    }
  }

  function clearMeter() {
    el.meter?.removeAttribute('data-reading');
  }

  function ensureCapture() {
    if (capture) return capture;
    capture = new CaptureController({
      windowSize,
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

  function syncListenButton() {
    if (!el.listen) return;
    const active = listenIntent && capture
      && (capture.state === CAPTURE_STATES.LISTENING || capture.state === CAPTURE_STATES.REQUESTING_PERMISSION);
    el.listen.setAttribute('aria-pressed', active ? 'true' : 'false');
    el.listen.textContent = active ? 'توقف شنیدن' : 'شروع شنیدن';
  }

  function stopReferenceForChange(reason) {
    referenceGeneration += 1;
    referencePlayer.stop(reason);
    if (session.snapshot().playbackActive) {
      session.setPlaybackActive(false, nowMs());
    }
    latestFrame = null;
    clearMeter();
  }

  function finishReferenceTone(generation, outcome) {
    if (generation !== referenceGeneration) return;
    const at = nowMs();
    if (session.snapshot().playbackActive) session.setPlaybackActive(false, at);
    if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    clearMeter();
    if (outcome.failed) {
      const text = message('referenceUnavailable', 'پخش نت مرجع ممکن نشد؛ دوباره تلاش کنید یا سیم را با نت مرجع دیگری بررسی کنید.');
      setStatusText(text, 'reference_unavailable');
      announce(text, 'reference_unavailable', { force: true });
    } else if (outcome.finished) {
      const text = message('referenceStopped', 'پخش نت مرجع پایان یافت؛ اکنون سیم را دوباره به صدا آورید.');
      setStatusText(text, 'reference_stopped');
      announce(text, 'reference_stopped', { force: true });
    } else if (lastStatusKey !== 'listening_background') {
      const text = message('referenceStopped', 'پخش نت مرجع پایان یافت؛ اکنون سیم را دوباره به صدا آورید.');
      setStatusText(text, 'reference_stopped');
      announce(text, 'reference_stopped');
    }
    render();
  }

  function handleReferenceClick() {
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit) {
      const text = message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.');
      setStatusText(text, 'preset_required');
      announce(text, 'preset_required', { force: true });
      return;
    }
    const generation = ++referenceGeneration;
    const at = nowMs();
    session.setPlaybackActive(true, at);
    latestFrame = null;
    clearMeter();
    const playingText = message('referencePlaying', 'نت مرجع در حال پخش است؛ پس از پایان آن سیم را دوباره به صدا آورید.');
    setStatusText(playingText, 'reference_playing');
    announce(playingText, 'reference_playing', { force: true });
    render();
    let playPromise;
    try {
      playPromise = referencePlayer.play(snapshot.selectedUnit.targetHz);
    } catch {
      finishReferenceTone(generation, { failed: true });
      return;
    }
    Promise.resolve(playPromise).then((result) => {
      if (generation !== referenceGeneration) return;
      const finished = Boolean(result && result.finished === true && result.stopped !== true);
      if (result && result.stopped === true && result.reason === 'background' && lastStatusKey === 'listening_background') {
        if (session.snapshot().playbackActive) session.setPlaybackActive(false, nowMs());
        latestFrame = null;
        clearMeter();
        render();
        return;
      }
      finishReferenceTone(generation, { finished });
    }, () => {
      if (generation !== referenceGeneration) return;
      finishReferenceTone(generation, { failed: true });
    });
  }

  function stopCaptureForChange(reason) {
    listenGeneration += 1;
    listenIntent = false;
    if (capture) capture.stop(reason);
    if (session.snapshot().state !== LISTENING_STATES.IDLE) session.stopListening();
    latestFrame = null;
    clearMeter();
    syncListenButton();
  }

  function handleModeChange() {
    if (!el.mode) return;
    const previous = model.snapshot();
    let result;
    try {
      result = model.selectMode(el.mode.value);
    } catch {
      return;
    }
    stopReferenceForChange('mode_changed');
    if (result.presetCleared) {
      stopCaptureForChange('mode_changed');
      const cleared = message('presetCleared', 'کوک انتخاب‌شده با دستگاه یا آواز جدید سازگار نیست؛ لطفاً یک کوک تازه انتخاب کنید.');
      setPresetMessage(cleared);
      setStatusText(message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.'), 'preset_required');
      clearMeter();
      announce(cleared, 'preset_cleared', { force: true });
    } else if (result.selectedRevisionId !== previous.selectedRevisionId) {
      const wasListening = listenIntent || (capture && capture.isActive());
      stopCaptureForChange('mode_changed');
      if (result.selectedRevisionId && result.revision) {
        session.replaceRevision(result.revision, { selectedUnitId: result.selectedUnitId });
        if (result.selectedUnitId && session.snapshot().selectedUnitId !== result.selectedUnitId) {
          session.selectUnit(result.selectedUnitId, nowMs());
        }
        if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
        if (wasListening) {
          const stopped = message('listeningStopped', 'شنیدن متوقف شد.');
          setStatusText(stopped, 'listening_stopped');
          announce(stopped, 'listening_stopped', { force: true });
        } else {
          setStatusText(IDLE_STATUS, 'idle');
        }
      } else {
        setPresetMessage(message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.'));
      }
      clearMeter();
    } else if (result.requiresExplicitPreset) {
      const required = message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.');
      setPresetMessage(required);
      setStatusText(required, 'preset_required');
    } else {
      setPresetMessage('');
    }
    render();
  }

  function handlePresetChange() {
    if (!el.preset) return;
    const presetId = el.preset.value;
    if (!presetId) return;
    const previous = model.snapshot();
    let next;
    try {
      next = model.selectPreset(presetId);
    } catch {
      const required = message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.');
      setPresetMessage(required);
      return;
    }
    if (next.selectedRevisionId === previous.selectedRevisionId) {
      setPresetMessage('');
      render();
      return;
    }
    const wasListening = listenIntent || (capture && capture.isActive());
    stopReferenceForChange('preset_changed');
    stopCaptureForChange('preset_changed');
    session.replaceRevision(next.revision, { selectedUnitId: next.selectedUnitId });
    if (next.selectedUnitId && session.snapshot().selectedUnitId !== next.selectedUnitId) {
      session.selectUnit(next.selectedUnitId, nowMs());
    }
    if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    clearMeter();
    setPresetMessage('');
    if (wasListening) {
      const stopped = message('listeningStopped', 'شنیدن متوقف شد.');
      setStatusText(stopped, 'listening_stopped');
      announce(stopped, 'listening_stopped', { force: true });
    } else {
      setStatusText(IDLE_STATUS, 'idle');
    }
    render();
  }

  function handleUnitSelect(unitId) {
    const current = model.snapshot();
    if (current.requiresExplicitPreset || !current.selectedUnitId) return;
    if (current.selectedUnitId === unitId) {
      if (session.snapshot().selectedUnitId !== unitId) {
        session.selectUnit(unitId, nowMs());
        if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
        render();
      }
      return;
    }
    if (referencePlayer.isPlaying() || session.snapshot().playbackActive) {
      stopReferenceForChange('target_changed');
    }
    try {
      model.selectUnit(unitId);
    } catch {
      return;
    }
    const next = model.snapshot();
    if (session.snapshot().revisionId !== next.selectedRevisionId) {
      session.replaceRevision(next.revision, { selectedUnitId: unitId });
    } else if (session.snapshot().selectedUnitId !== unitId) {
      session.selectUnit(unitId, nowMs());
    }
    if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    clearMeter();
    if (session.snapshot().state === LISTENING_STATES.IDLE) {
      setStatusText(IDLE_STATUS, 'idle');
    } else {
      setStatusText(message('listeningStarted', 'شنیدن آغاز شد.'), 'listening_started');
    }
    render();
  }

  async function handleListenClick() {
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit) {
      const required = message('presetRequired', 'برای شروع، یک کوک انتخاب کنید.');
      setStatusText(required, 'preset_required');
      announce(required, 'preset_required', { force: true });
      return;
    }
    const controller = ensureCapture();
    if (listenIntent && (controller.state === CAPTURE_STATES.LISTENING || controller.state === CAPTURE_STATES.REQUESTING_PERMISSION)) {
      listenGeneration += 1;
      listenIntent = false;
      controller.stop('user');
      session.stopListening();
      latestFrame = null;
      clearMeter();
      syncListenButton();
      const stopped = message('listeningStopped', 'شنیدن متوقف شد.');
      setStatusText(stopped, 'listening_stopped');
      announce(stopped, 'listening_stopped', { force: true });
      render();
      return;
    }
    if (referencePlayer.isPlaying() || session.snapshot().playbackActive) {
      referenceGeneration += 1;
      referencePlayer.stop('listen_started');
      if (session.snapshot().playbackActive) session.setPlaybackActive(false, nowMs());
      latestFrame = null;
      clearMeter();
    }
    if (controller.state !== CAPTURE_STATES.IDLE) {
      controller.stop('retry');
    }
    const generation = ++listenGeneration;
    listenIntent = true;
    const requesting = message('micRequesting', 'در حال درخواست دسترسی میکروفون…');
    setStatusText(requesting, 'mic_requesting');
    announce(requesting, 'mic_requesting', { force: true });
    syncListenButton();
    render();
    const result = await controller.start();
    if (generation !== listenGeneration || !listenIntent) {
      if (result && result.ok === true) controller.stop('stale_start');
      return;
    }
    if (!result || result.ok !== true) {
      listenIntent = false;
      session.stopListening();
      latestFrame = null;
      clearMeter();
      syncListenButton();
      render();
      return;
    }
    const nowSnapshot = model.snapshot();
    if (nowSnapshot.selectedUnitId && session.snapshot().selectedUnitId !== nowSnapshot.selectedUnitId) {
      session.selectUnit(nowSnapshot.selectedUnitId, nowMs());
    }
    session.startListening(nowMs());
    controller.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    clearMeter();
    if (!session.snapshot().playbackActive) {
      const started = message('listeningStarted', 'شنیدن آغاز شد.');
      setStatusText(started, 'listening_started');
      announce(started, 'listening_started', { force: true });
    }
    syncListenButton();
    render();
  }

  function handleRecheckAll() {
    if (model.snapshot().requiresExplicitPreset) return;
    stopReferenceForChange('recheck');
    session.recheckAll();
    if (capture) capture.setTargetRevision(session.snapshot().targetRevisionToken);
    latestFrame = null;
    clearMeter();
    const text = message('recheckAll', 'همهٔ سیم‌ها برای بازبینی علامت‌گذاری شدند. هر سیم باید با صدای تازه دوباره بررسی شود.');
    setStatusText(text, 'recheck_all');
    announce(text, 'recheck_all', { force: true });
    render();
  }

  function clearCaptureSession(reason) {
    listenGeneration += 1;
    listenIntent = false;
    session.stopListening();
    latestFrame = null;
    clearMeter();
    syncListenButton();
    const background = reason === 'background' || reason === 'pagehide' || reason === 'freeze';
    const text = background
      ? message('listeningBackground', 'شنیدن به دلیل خروج از صفحه یا رفتن به پس‌زمینه متوقف شد؛ برای ادامه دوباره شروع شنیدن را بزنید.')
      : message('listeningStopped', 'شنیدن متوقف شد.');
    const key = background ? 'listening_background' : 'listening_stopped';
    setStatusText(text, key);
    announce(text, key, { force: true });
    render();
  }

  function handleCaptureState({ state, reason }) {
    if (state === CAPTURE_STATES.REQUESTING_PERMISSION) {
      setStatusText(message('micRequesting', 'در حال درخواست دسترسی میکروفون…'), 'mic_requesting');
      syncListenButton();
    } else if (state === CAPTURE_STATES.LISTENING) {
      if (listenIntent) syncListenButton();
    } else if (state === CAPTURE_STATES.IDLE) {
      if ((reason === 'background' || reason === 'pagehide' || reason === 'freeze') && (listenIntent || session.snapshot().state !== LISTENING_STATES.IDLE)) {
        clearCaptureSession(reason);
      } else if (reason === 'user' && listenIntent) {
        clearCaptureSession('user');
      } else {
        syncListenButton();
      }
    } else if (state === CAPTURE_STATES.DENIED) {
      failCapture(message('micDenied', 'دسترسی میکروفون داده نشد. برای شنیدن، اجازهٔ میکروفون را در مرورگر فعال کنید.'), 'mic_denied');
    } else if (state === CAPTURE_STATES.NO_DEVICE) {
      failCapture(message('micNoDevice', 'میکروفونی یافت نشد. اتصال میکروفون را بررسی کنید.'), 'mic_no_device');
    } else if (state === CAPTURE_STATES.DEVICE_BUSY) {
      failCapture(message('micBusy', 'میکروفون در دسترس نیست یا در برنامهٔ دیگری استفاده می‌شود.'), 'mic_busy');
    } else if (state === CAPTURE_STATES.SUSPENDED) {
      failCapture(message('micSuspended', 'صدای مرورگر آماده نشد؛ دوباره شروع شنیدن را بزنید.'), 'mic_suspended');
    } else if (state === CAPTURE_STATES.INSECURE_CONTEXT) {
      failCapture(message('micInsecure', 'برای شنیدن، صفحه باید با HTTPS باز شود.'), 'mic_insecure');
    } else if (state === CAPTURE_STATES.INTERRUPTED) {
      failCapture(message('micInterrupted', 'شنیدن قطع شد؛ دوباره شنیدن را بزنید.'), 'mic_interrupted');
    } else if (state === CAPTURE_STATES.UNAVAILABLE) {
      failCapture(message('micUnavailable', 'شنیدن صدای میکروفون در این مرورگر ممکن نیست.'), 'mic_unavailable');
    }
  }

  function failCapture(text, key) {
    listenGeneration += 1;
    listenIntent = false;
    session.stopListening();
    latestFrame = null;
    clearMeter();
    syncListenButton();
    setStatusText(text, key);
    announce(text, key, { force: true });
    render();
  }

  function handleCaptureFrame(frame) {
    if (!frame || !(frame.samples instanceof Float32Array)) return;
    const snapshot = model.snapshot();
    if (!snapshot.selectedUnit || !snapshot.selectedRevisionId) return;
    if (frame.samples.length !== windowSize) return;
    const sessionSnapshot = session.snapshot();
    const token = sessionSnapshot.targetRevisionToken;
    if (frame.targetRevision !== token) return;
    if (sessionSnapshot.state === LISTENING_STATES.IDLE || sessionSnapshot.state === LISTENING_STATES.PAUSED) return;
    const timestampMs = typeof frame.timestampMs === 'number' && Number.isFinite(frame.timestampMs)
      ? frame.timestampMs
      : nowMs();
    if (sessionSnapshot.playbackActive || timestampMs < sessionSnapshot.settlingUntilMs) {
      // Analysis is deliberately skipped while reference playback or its
      // settling period is active; prior evidence has already been cleared.
      return;
    }
    const analysis = analyzer.analyze(frame.samples, frame.sampleRate);
    if (!analysis || analysis.skipped) return;
    const result = session.handleFrame({
      detectedHz: analysis.detectedHz,
      clarity: analysis.clarity,
      timestampMs,
      targetRevision: frame.targetRevision,
      signal: analysis.signal,
    });
    if (result && result.discarded === 'stale_target') return;
    const measured = analysis.quality === 'ok' && typeof analysis.detectedHz === 'number' && Number.isFinite(analysis.detectedHz)
      ? analysis.detectedHz
      : null;
    if (measured !== null) {
      latestFrame = {
        unitId: snapshot.selectedUnit.unitId,
        revisionId: snapshot.selectedRevisionId,
        detectedHz: measured,
        clarity: analysis.clarity,
        deltaCents: result && typeof result.deltaCents === 'number' ? result.deltaCents : null,
        timestampMs,
      };
    } else if (result && result.discarded !== 'stabilizing' && result.discarded !== 'fresh_onset_required') {
      latestFrame = null;
    }
    renderFeedback(result);
    render();
  }

  function renderFeedback(result) {
    if (!result) return;
    const discarded = result.discarded || '';
    const state = result.state;
    if (discarded === 'stale_target' || discarded === 'not_listening' || discarded === 'playback_suppressed'
      || discarded === 'settling' || discarded === 'paused') {
      if (state === LISTENING_STATES.PAUSED || discarded === 'playback_suppressed' || discarded === 'settling') clearMeter();
      return;
    }
    if (discarded === 'repeated_timestamp' || discarded === 'non_monotonic_timestamp') {
      clearMeter();
      return;
    }
    if (discarded === 'silent' || discarded === 'empty' || discarded === 'weak') {
      clearMeter();
      const text = message('weakSignal', 'صدای کافی شنیده نمی‌شود؛ سیم را جداگانه و محکم‌تر به صدا آورید.');
      setStatusText(text, 'weak_signal');
      announce(text, 'weak_signal');
      return;
    }
    if (discarded === 'clipped') {
      clearMeter();
      const text = message('clippedSignal', 'صدا بیش از حد بلند است؛ کمی دورتر از ساز بنوازید.');
      setStatusText(text, 'clipped_signal');
      announce(text, 'clipped_signal');
      return;
    }
    if (discarded === 'mixed') {
      clearMeter();
      const text = message('mixedSignal', 'صدای بیش از یک سیم یا صدای نامشخص شنیده شد؛ فقط یک سیم را به صدا درآورید.');
      setStatusText(text, 'mixed_signal');
      announce(text, 'mixed_signal');
      return;
    }
    if (discarded === 'out_of_range' || state === LISTENING_STATES.OUT_OF_RANGE) {
      clearMeter();
      const text = message('outOfRange', 'صدای شنیده‌شده خارج از محدودهٔ قابل‌اعتماد این سیم است؛ سیم انتخاب‌شده را دوباره و به‌تنهایی به صدا درآورید.');
      setStatusText(text, 'out_of_range');
      announce(text, 'out_of_range');
      return;
    }
    if (discarded === 'fresh_onset_required') {
      clearMeter();
      const text = message('freshOnsetRequired', 'برای شروع دوباره، پس از سکوت سیم انتخاب‌شده را تازه به صدا درآورید.');
      setStatusText(text, 'fresh_onset_required');
      announce(text, 'fresh_onset_required');
      return;
    }
    if (discarded === 'octave_ambiguity' || discarded === 'implausible_pitch' || discarded === 'unreliable_pitch'
      || discarded === 'ambiguous' || discarded === 'invalid_frame' || discarded === 'detector_error') {
      clearMeter();
      const text = message('ambiguousPitch', 'نت اندازه‌گیری‌شده با نت هدف هم‌خوان نیست؛ سیم و گوشی مشخص‌شده را بررسی کنید.');
      setStatusText(text, 'ambiguous_pitch');
      announce(text, 'ambiguous_pitch');
      return;
    }
    if (discarded === 'needs_quiet_reset' || discarded === 'quiet_reset' || discarded === 'stabilizing') {
      clearMeter();
      if (discarded === 'stabilizing') setStatusText('در حال شنیدن نت…', 'stabilizing');
      return;
    }
    if (result.completed) {
      const progress = session.snapshot().progress;
      clearMeter();
      el.meter?.setAttribute('data-reading', 'tuned');
      if (progress.total > 0 && progress.tunedCount === progress.total) {
        const text = message('allTuned', 'هر چهار سیم کوک شد.');
        setStatusText(text, 'all_tuned');
        announce(text, 'all_tuned', { force: true });
      } else {
        const progressText = formatProgressFa(progress.tunedCount, progress.total);
        const text = `${message('tuned', 'سیم انتخاب‌شده کوک شد.')} ${progressText}`.trim();
        setStatusText(text, 'tuned');
        announce(text, `tuned:${result.unitId || ''}:${progress.tunedCount}`, { force: true });
      }
      return;
    }
    if (result.alreadyTuned) {
      clearMeter();
      el.meter?.setAttribute('data-reading', 'tuned');
      const progress = session.snapshot().progress;
      const text = `${message('tuned', 'سیم انتخاب‌شده کوک شد.')} ${formatProgressFa(progress.tunedCount, progress.total)}`.trim();
      setStatusText(text, 'tuned');
      return;
    }
    if (state === LISTENING_STATES.BELOW || state === LISTENING_STATES.ABOVE) {
      const text = state === LISTENING_STATES.BELOW
        ? message('belowTarget', 'صدا از نت هدف پایین‌تر است. سیم و گوشی مشخص‌شده را بررسی کنید.')
        : message('aboveTarget', 'صدا از نت هدف بالاتر است. سیم و گوشی مشخص‌شده را بررسی کنید.');
      el.meter?.setAttribute('data-reading', state);
      const offset = Math.min(46, Math.max(7, Math.abs(result.deltaCents) / 2));
      el.meter?.style.setProperty('--position', `${50 + (state === LISTENING_STATES.BELOW ? -offset : offset)}%`);
      setStatusText(text, state);
      announce(text, state);
      return;
    }
    if (state === LISTENING_STATES.IN_TOLERANCE) {
      clearMeter();
      el.meter?.setAttribute('data-reading', 'near');
      const text = message('inTolerance', 'صدا نزدیک نت هدف است؛ کمی پایدار نگه دارید.');
      setStatusText(text, 'in_tolerance');
      announce(text, 'in_tolerance');
      return;
    }
    if (state === LISTENING_STATES.UNRELIABLE) {
      clearMeter();
      const text = message('noStablePitch', 'نت پایدار و روشنی شنیده نشد؛ سیم انتخاب‌شده را دوباره به صدا درآورید.');
      setStatusText(text, 'unreliable');
      announce(text, 'unreliable');
    }
  }

  function setPresetMessage(text) {
    if (el.presetMessage) el.presetMessage.textContent = text || '';
  }

  function syncPresetOptions(snapshot) {
    if (el.mode && el.mode.value !== snapshot.selectedModeId) el.mode.value = snapshot.selectedModeId;
    if (!el.preset) return;
    const signature = `${snapshot.selectedModeId}|${snapshot.presets.map((preset) => preset.presetId).join(',')}`;
    if (signature !== lastPresetOptionsSignature) {
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.disabled = true;
      placeholder.textContent = 'انتخاب کوک';
      const options = [placeholder];
      for (const preset of snapshot.presets) {
        const option = document.createElement('option');
        option.value = preset.presetId;
        option.textContent = preset.nameFa;
        options.push(option);
      }
      el.preset.replaceChildren(...options);
      lastPresetOptionsSignature = signature;
    }
    if (snapshot.selectedPresetId) {
      if (el.preset.value !== snapshot.selectedPresetId) el.preset.value = snapshot.selectedPresetId;
    } else if (el.preset.selectedIndex !== 0) {
      el.preset.selectedIndex = 0;
    }
  }

  function syncStaticPresentation(snapshot) {
    const unitsById = new Map(snapshot.units.map((unit) => [unit.unitId, unit]));
    const key = snapshot.requiresExplicitPreset
      ? `none|${snapshot.selectedModeId}`
      : snapshot.units.map((unit) => `${unit.unitId}:${unit.pegId}:${unit.displayLabel}:${unit.noteLabelFa}`).join('|');
    if (key === lastStaticKey) return;
    lastStaticKey = key;
    if (el.noteList) {
      for (const row of el.noteList.querySelectorAll('[data-tuner-note-unit]')) {
        const unitId = row.getAttribute('data-tuner-note-unit');
        const unit = unitsById.get(unitId);
        const variant = variantUnitById.get(unitId);
        const noteSpan = row.querySelector('.dzn-tuner__note-label');
        const labelSpan = row.querySelector('.dzn-tuner__unit-label');
        if (noteSpan) noteSpan.textContent = unit ? unit.noteLabelFa : '—';
        if (labelSpan) labelSpan.textContent = unit ? unit.displayLabel : (variant ? variant.displayLabel : '');
      }
    }
    for (const node of rootEl.querySelectorAll('[data-unit-id]')) {
      const unitId = node.getAttribute('data-unit-id');
      const unit = unitsById.get(unitId);
      const variant = variantUnitById.get(unitId);
      const displayLabel = unit ? unit.displayLabel : (variant ? variant.displayLabel : '');
      const noteLabel = unit ? unit.noteLabelFa : '—';
      const unitName = node.querySelector('.dzn-tuner__unit-name');
      const unitNote = node.querySelector('.dzn-tuner__unit-note');
      if (unitName) unitName.textContent = displayLabel;
      if (unitNote) unitNote.textContent = noteLabel;
      if (node.hasAttribute('data-tuner-peg') || node.hasAttribute('data-tuner-string')) {
        const variantIndex = variant ? variant.index : 0;
        const pegIndex = persianIndex(variantIndex + 1);
        node.setAttribute(
          'aria-label',
          unit
            ? `${displayLabel}، ${noteLabel}، گوشی ${pegIndex}`
            : `${displayLabel}، بدون کوک انتخاب‌شده`
        );
      }
    }
    lastUnitAriaKey = '';
  }

  function syncUnitAria(snapshot, statusByUnit, noPreset) {
    const key = `${snapshot.selectedModeId}|${snapshot.selectedPresetId || ''}|${snapshot.units.map((unit) => `${unit.unitId}:${unit.noteLabelFa}`).join(',')}|${Array.from(statusByUnit.entries()).map(([id, status]) => `${id}:${status}`).join(',')}|${noPreset ? '1' : '0'}`;
    if (key === lastUnitAriaKey) return;
    lastUnitAriaKey = key;
    for (const button of rootEl.querySelectorAll('[data-tuner-unit-button]')) {
      const unitId = button.getAttribute('data-unit-id');
      const unit = snapshot.units.find((item) => item.unitId === unitId);
      const variant = variantUnitById.get(unitId);
      const index = variant ? persianIndex(variant.index + 1) : '';
      const displayLabel = unit ? unit.displayLabel : (variant ? variant.displayLabel : '');
      const noteLabel = unit ? unit.noteLabelFa : '—';
      const unitStatus = noPreset ? 'not_started' : (statusByUnit.get(unitId) || 'not_started');
      const statusLabel = statusLabels[unitStatus] || statusLabels.not_started || '';
      button.setAttribute(
        'aria-label',
        noPreset
          ? `${displayLabel}، سیم ${index}، بدون کوک انتخاب‌شده`
          : `${displayLabel}، ${noteLabel}، سیم ${index}، ${statusLabel}`
      );
    }
  }

  function render() {
    const snapshot = model.snapshot();
    const sessionSnapshot = session.snapshot();
    syncPresetOptions(snapshot);
    syncStaticPresentation(snapshot);
    const noPreset = snapshot.requiresExplicitPreset || !snapshot.selectedUnit;
    const selectedId = snapshot.selectedUnitId;

    for (const node of rootEl.querySelectorAll('[data-tuner-select]')) {
      const unitId = node.getAttribute('data-tuner-select');
      const selected = !noPreset && unitId === selectedId;
      node.classList.toggle('is-selected', selected);
      node.setAttribute('aria-pressed', selected ? 'true' : 'false');
      if (noPreset) {
        node.setAttribute('aria-disabled', 'true');
        if (node.tagName === 'BUTTON') node.disabled = true;
        else node.setAttribute('tabindex', '-1');
      } else {
        node.removeAttribute('aria-disabled');
        if (node.tagName === 'BUTTON') node.disabled = false;
        else node.setAttribute('tabindex', node.hasAttribute('data-tuner-peg') ? '0' : '-1');
      }
    }

    const selectedUnit = snapshot.selectedUnit;
    if (el.selectedSummary) {
      el.selectedSummary.textContent = selectedUnit
        ? selectedUnit.displayLabel
        : 'کوکی انتخاب نشده است.';
    }
    if (el.targetNote) el.targetNote.textContent = selectedUnit ? selectedUnit.noteLabelFa : '—';
    if (el.listen) {
      el.listen.disabled = noPreset;
      el.listen.setAttribute('aria-disabled', noPreset ? 'true' : 'false');
    }
    if (el.reference) {
      el.reference.disabled = noPreset;
      el.reference.setAttribute('aria-disabled', noPreset ? 'true' : 'false');
    }
    if (el.recheck) {
      el.recheck.disabled = noPreset;
      el.recheck.setAttribute('aria-disabled', noPreset ? 'true' : 'false');
    }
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
    if (!noPreset) {
      for (const unit of sessionSnapshot.progress.units) {
        statusByUnit.set(unit.unitId, unit.status);
        if (unit.status === 'tuned') tunedCount += 1;
      }
    }
    const total = snapshot.units.length || snapshot.instrument.stringCount || 4;
    const progressText = formatProgressFa(noPreset ? 0 : tunedCount, total);
    if (el.progress) el.progress.textContent = progressText;
    for (const button of rootEl.querySelectorAll('[data-tuner-unit-button]')) {
      const status = button.querySelector('[data-tuner-unit-status]');
      if (!status) continue;
      const unitId = button.getAttribute('data-unit-id');
      const unitStatus = noPreset ? 'not_started' : (statusByUnit.get(unitId) || 'not_started');
      status.textContent = statusLabels[unitStatus] || statusLabels.not_started || '';
      button.setAttribute('data-unit-status', unitStatus);
    }
    syncUnitAria(snapshot, statusByUnit, noPreset);
    if (progressText !== lastProgressAnnouncement) lastProgressAnnouncement = progressText;

    const allTuned = !noPreset && total > 0 && tunedCount === total;
    if (el.completion) {
      el.completion.hidden = !allTuned;
      el.completion.textContent = allTuned ? message('allTuned', 'هر چهار سیم کوک شد.') : '';
    }
    completionVisible = allTuned;

    syncListenButton();
  }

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
          if (node.getAttribute('aria-disabled') === 'true') return;
          handleUnitSelect(node.getAttribute('data-tuner-select'));
        }
      });
    }
  }

  globalThis.addEventListener('pagehide', () => {
    referenceGeneration += 1;
    listenGeneration += 1;
    listenIntent = false;
    try {
      Promise.resolve(referencePlayer.dispose()).catch(() => {});
    } catch {
      // Teardown is best-effort.
    }
    if (capture) capture.stop('pagehide');
    if (session.snapshot().playbackActive) session.setPlaybackActive(false, nowMs());
    session.stopListening();
    latestFrame = null;
    clearMeter();
    syncListenButton();
  });

  render();
}
