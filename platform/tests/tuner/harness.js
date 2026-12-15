import { analyzeSignal } from '../../../theme/assets/js/tuner/signal-quality.js';
import { analyzeSpectralPeaks } from '../../../theme/assets/js/tuner/spectral-check.js';
import { createDetectorAdapter } from '../../../theme/assets/js/tuner/detector-adapter.js';
import { TuningSession, LISTENING_STATES } from '../../../theme/assets/js/tuner/tuning-session.js';
import { deltaCents, targetHz } from '../../../theme/assets/js/tuner/tuning-math.js';
import { CaptureController } from '../../../theme/assets/js/tuner/capture-controller.js';
import { ReferenceTonePlayer } from '../../../theme/assets/js/tuner/reference-tone.js';
import { runBenchmark } from './benchmark-core.js';

const $ = (id) => document.getElementById(id);
const tuning = await (await fetch('../fixtures/tuner-tuning-cases.json')).json();
const scenario = await (await fetch('../fixtures/tuner-phase1-synthetic-scenarios.json')).json();
const revision = tuning.validRevision;
const WINDOW_SIZE = scenario.dataset_definition.window_size;
const SESSION_CONFIG = scenario.dataset_definition.session_config;
const SIGNAL_OPTIONS = scenario.dataset_definition.signal_options;

const env = {
  userAgent: navigator.userAgent,
  secureContext: window.isSecureContext,
  hasAudioContext: typeof (window.AudioContext || window.webkitAudioContext) === 'function',
  hasMediaDevices: Boolean(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),
  standaloneDisplay: window.matchMedia ? window.matchMedia('(display-mode: standalone)').matches : null,
  touchPoints: navigator.maxTouchPoints || 0,
  devicePixelRatio: window.devicePixelRatio,
  fixtureSampleRates: scenario.dataset_definition.sample_rates_hz,
  fixtureWindowSize: WINDOW_SIZE,
  fixtureFrameCadenceMs: scenario.dataset_definition.frame_cadence_ms,
};
$('env').textContent = JSON.stringify(env, null, 2);

// --- Reference tone ---------------------------------------------------------
const toneStatus = $('tone-status');
const tonePlayer = new ReferenceTonePlayer({
  onStateChange: ({ state }) => { toneStatus.textContent = `tone: ${state}`; },
  onError: ({ code }) => { toneStatus.textContent = `tone error: ${code}`; },
});
tonePlayer.attachLifecycle();
for (const button of document.querySelectorAll('[data-tone]')) {
  button.addEventListener('click', () => {
    tonePlayer.play(Number(button.dataset.tone)).catch((error) => {
      toneStatus.textContent = `tone error: ${error.code || error.message}`;
    });
  });
}
$('stop-tone').addEventListener('click', () => tonePlayer.stop('user'));

// --- Live microphone capture + production pipeline --------------------------
const unitSelect = $('unit-select');
for (const unit of revision.units) {
  const option = document.createElement('option');
  option.value = unit.unit_id;
  option.textContent = `${unit.display_label} — ${unit.base_note || unit.target.base_note}${unit.target.octave || ''}`;
  unitSelect.appendChild(option);
}
const session = new TuningSession({ revision, config: SESSION_CONFIG });
let adapter = createDetectorAdapter({ windowSize: WINDOW_SIZE });
let liveFrames = 0;
let liveCompleted = 0;
let liveFirstReadingMs = null;
let liveErrors = [];
const liveOutput = $('live');
const micState = $('mic-state');

const controller = new CaptureController({
  windowSize: WINDOW_SIZE,
  frameCadenceMs: scenario.dataset_definition.frame_cadence_ms,
  onStateChange: ({ state, reason, errorCode }) => {
    micState.textContent = `capture: ${state}${reason ? ` (${reason})` : ''}${errorCode ? ` [${errorCode}]` : ''}`;
  },
  onError: ({ code }) => { liveErrors.push(code); },
  onFrame: (frame) => {
    const signal = analyzeSignal(frame.samples, SIGNAL_OPTIONS);
    let detection = { hz: null, clarity: 0 };
    let effectiveSignal = signal;
    if (signal.ok) {
      detection = adapter.detect(frame.samples, frame.sampleRate);
      if (detection.hz !== null) {
        const spectral = analyzeSpectralPeaks(frame.samples, frame.sampleRate, detection.hz);
        if (spectral.mixed) effectiveSignal = { ...signal, ok: false, reason: 'mixed' };
      }
    }
    const result = session.handleFrame({
      detectedHz: detection.hz,
      clarity: detection.clarity,
      timestampMs: frame.timestampMs,
      targetRevision: frame.targetRevision,
      signal: effectiveSignal,
    });
    liveFrames += 1;
    if (result.completed) liveCompleted += 1;
    if (result.accepted && liveFirstReadingMs === null) liveFirstReadingMs = frame.timestampMs;
    const snap = session.snapshot();
    const target = snap.selectedUnit ? snap.selectedUnit.targetHz : null;
    const delta = detection.hz !== null && target ? deltaCents(detection.hz, target) : null;
    liveOutput.textContent = JSON.stringify({
      liveFrames,
      completed: liveCompleted,
      firstReadingMs: liveFirstReadingMs,
      sampleRate: frame.sampleRate,
      windowSize: frame.windowSize,
      state: snap.state,
      selectedUnit: snap.selectedUnitId,
      progress: `${snap.progress.tunedCount} of ${snap.progress.total}`,
      statuses: snap.progress.units.map((u) => ({ unit: u.unitId, status: u.status })),
      signal: effectiveSignal,
      hz: detection.hz,
      clarity: detection.clarity,
      deltaCents: delta,
      direction: result.direction || null,
      discarded: result.discarded || null,
      playbackActive: snap.playbackActive,
      errors: liveErrors,
    }, null, 2);
  },
});
controller.attachLifecycle();
liveOutput.textContent = JSON.stringify({ state: 'idle', selectedUnit: session.selectedUnitId }, null, 2);

function syncTarget() {
  session.selectUnit(unitSelect.value);
  controller.setTargetRevision(session.targetRevisionToken);
}
unitSelect.addEventListener('change', syncTarget);
syncTarget();

$('start-mic').addEventListener('click', () => {
  liveFrames = 0;
  liveCompleted = 0;
  liveFirstReadingMs = null;
  liveErrors = [];
  session.startListening(performance.now());
  controller.setTargetRevision(session.targetRevisionToken);
  controller.start().then((result) => {
    if (!result.ok && !result.stale) session.interrupt();
  });
});
$('stop-mic').addEventListener('click', () => {
  controller.stop('user');
  session.stopListening();
});
$('recheck-all').addEventListener('click', () => {
  session.recheckAll();
  liveCompleted = 0;
  liveFirstReadingMs = null;
});
liveOutput.textContent += '';

// --- Synthetic benchmark ----------------------------------------------------
$('run-benchmark').addEventListener('click', () => {
  const output = $('benchmark');
  output.textContent = 'running…';
  // Yield once so the browser paints the running state before the CPU work.
  setTimeout(() => {
    try {
      const report = runBenchmark(scenario, revision);
      output.textContent = JSON.stringify({
        version: report.version,
        syntheticOnly: report.syntheticOnly,
        passed: report.passed,
        runs: report.runs.map((run) => ({ sampleRate: run.sampleRate, aggregate: run.aggregate })),
      }, null, 2);
    } catch (error) {
      output.textContent = `benchmark error: ${error.stack || error.message}`;
    }
  }, 20);
});

// --- Labelled file playback -------------------------------------------------
$('wav-file').addEventListener('change', async (event) => {
  const output = $('wav-result');
  const file = event.target.files && event.target.files[0];
  if (!file) return;
  output.textContent = 'decoding…';
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    const decoded = await ctx.decodeAudioData(await file.arrayBuffer());
    const sampleRate = decoded.sampleRate;
    await ctx.close();
    const samples = decoded.getChannelData(0);
    const localAdapter = createDetectorAdapter({ windowSize: WINDOW_SIZE });
    const localSession = new TuningSession({ revision, config: SESSION_CONFIG });
    localSession.startListening(0);
    localSession.selectUnit(unitSelect.value);
    const reusable = new Float32Array(WINDOW_SIZE);
    const windowMs = (WINDOW_SIZE / sampleRate) * 1000;
    const cadenceMs = scenario.dataset_definition.frame_cadence_ms;
    let signalFrames = 0;
    let detectedFrames = 0;
    let firstReadingMs = null;
    let firstCompletionMs = null;
    let falseCompletions = 0;
    let totalDetectMs = 0;
    let detectCalls = 0;
    let completed = 0;
    const detectedHzSamples = [];
    const totalFrames = Math.floor((samples.length / sampleRate * 1000 - windowMs) / cadenceMs) + 1;
    for (let f = 0; f < totalFrames; f += 1) {
      const timestampMs = Math.round(windowMs + f * cadenceMs);
      const start = Math.round((timestampMs / 1000) * sampleRate) - WINDOW_SIZE;
      for (let i = 0; i < WINDOW_SIZE; i += 1) {
        const idx = start + i;
        reusable[i] = idx >= 0 && idx < samples.length ? samples[idx] : 0;
      }
      let signal = analyzeSignal(reusable, SIGNAL_OPTIONS);
      let detection = { hz: null, clarity: 0 };
      if (signal.ok) {
        signalFrames += 1;
        const began = performance.now();
        detection = localAdapter.detect(reusable, sampleRate);
        const elapsed = performance.now() - began;
        detectCalls += 1;
        totalDetectMs += elapsed;
        if (detection.hz !== null) {
          const spectral = analyzeSpectralPeaks(reusable, sampleRate, detection.hz);
          if (spectral.mixed) signal = { ...signal, ok: false, reason: 'mixed' };
        }
        if (signal.ok && detection.hz !== null && detection.clarity >= SESSION_CONFIG.minClarity) {
          detectedFrames += 1;
          if (firstReadingMs === null) firstReadingMs = timestampMs;
          if (detectedHzSamples.length < 200) detectedHzSamples.push(detection.hz);
        }
      }
      const selected = localSession.snapshot().selectedUnit;
      const result = localSession.handleFrame({
        detectedHz: detection.hz,
        clarity: detection.clarity,
        timestampMs,
        targetRevision: localSession.targetRevisionToken,
        signal,
      });
      if (result.completed) {
        completed += 1;
        if (firstCompletionMs === null) firstCompletionMs = timestampMs;
      }
      if (result.direction && selected) {
        const trueDelta = deltaCents(detection.hz, selected.targetHz);
        if (Math.abs(trueDelta) <= SESSION_CONFIG.toleranceCents) falseCompletions += 1;
      }
    }
    detectedHzSamples.sort((a, b) => a - b);
    const medianHz = detectedHzSamples.length ? detectedHzSamples[Math.floor(detectedHzSamples.length / 2)] : null;
    output.textContent = JSON.stringify({
      file: file.name,
      bytes: file.size,
      decodedSampleRate: sampleRate,
      decodedDurationSeconds: decoded.duration,
      windowSize: WINDOW_SIZE,
      windowMs,
      cadenceMs,
      frames: totalFrames,
      signalFrames,
      detectedFrames,
      validDetectionRate: signalFrames ? detectedFrames / signalFrames : null,
      firstReadingMs,
      firstCompletionMs,
      completed,
      falseCompletions,
      detectedMedianHz: medianHz,
      detectMeanMs: detectCalls ? totalDetectMs / detectCalls : null,
      targetHz: targetHz(localSession.snapshot().selectedUnit ? localSession.snapshot().selectedUnit : { base_note: 'A', octave: 4, accidental: 'natural' }),
      note: 'Unlabelled local playback only; ground-truth manifest, consent and provenance are required before this counts as real evidence.',
    }, null, 2);
  } catch (error) {
    output.textContent = `decode/analysis error: ${error.name || ''} ${error.message || error}`;
  }
});
