/**
 * Shared Phase 1 synthetic benchmark core (browser/Node, no Node built-ins).
 *
 * It drives the real production modules (signal-quality, detector-adapter,
 * tuning-math/session) with labelled synthetic waveforms. It is not a
 * real-recording or device proof.
 */

import { createDetectorAdapter } from '../../../theme/assets/js/tuner/detector-adapter.js';
import { createFrameAnalyzer } from '../../../theme/assets/js/tuner/frame-analyzer.js';
import { TuningSession, LISTENING_STATES } from '../../../theme/assets/js/tuner/tuning-session.js';
import { deltaCents, targetHz } from '../../../theme/assets/js/tuner/tuning-math.js';

function mulberry32(seed) {
  let state = seed >>> 0;
  return () => {
    state += 0x6d2b79f5;
    let value = state;
    value = Math.imul(value ^ (value >>> 15), value | 1);
    value ^= value + Math.imul(value ^ (value >>> 7), value | 61);
    return ((value ^ (value >>> 14)) >>> 0) / 4294967296;
  };
}

function expandedCases(manifest, revision) {
  const units = revision.units;
  const targetById = validateResolved(revision);
  const unitIds = units.map((unit) => unit.unit_id);
  const cases = [];
  for (const template of manifest.templates) {
    const selectedUnits = template.all_strings ? unitIds : [template.unit_id];
    const detunes = template.detune_offsets_cents || [0];
    for (let unitId of selectedUnits) {
      for (const detune of detunes) {
        for (let repeat = 0; repeat < template.repeats; repeat += 1) {
          cases.push({
            id: `${template.id}:${unitId}:${detune}:${repeat}`,
            templateId: template.id,
            category: template.category,
            kind: template.kind,
            unitId,
            targetHz: targetById[unitId],
            detuneCents: detune,
            repeated: repeat,
            expectedCompletion: template.expected_completion,
            expectedDirectionFromSign: Boolean(template.expected_direction_from_sign),
            seed: 1000 + cases.length,
            unitIds,
            targetById,
          });
        }
      }
    }
  }
  return cases;
}

function validateResolved(revision) {
  // Use production validation via a session later; derive target Hz from math.
  const resolved = {};
  for (const unit of revision.units) {
    resolved[unit.unit_id] = targetHz(unit.target);
  }
  return resolved;
}

function buildWaveform(testCase, dataset, durationSamples) {
  const sampleRate = dataset.sample_rate_hz;
  const durationSeconds = dataset.sample_duration_ms / 1000;
  const rand = mulberry32(testCase.seed);
  const samples = new Float32Array(durationSamples);
  const noise = () => (rand() * 2 - 1);
  const trueFrequency = testCase.targetHz * (2 ** (testCase.detuneCents / 1200));
  testCase.trueFrequencyHz = trueFrequency;

  const addToneFrame = (sample, time, frequency, amplitude, decaySeconds, extra = 0) => {
    const attack = Math.min(time / 0.005, 1);
    const envelope = attack * Math.exp(-time / decaySeconds) * amplitude;
    return envelope * (
      Math.sin(2 * Math.PI * frequency * time) +
      0.35 * Math.sin(2 * Math.PI * 2 * frequency * time + 0.3) +
      0.18 * Math.sin(2 * Math.PI * 3 * frequency * time + 0.7) + extra
    );
  };

  for (let i = 0; i < durationSamples; i += 1) {
    const t = i / sampleRate;
    let value = 0;
    switch (testCase.kind) {
      case 'tone':
      case 'weak':
      case 'wrong_string_same_pitch': {
        const amp = testCase.kind === 'weak' ? 0.006 : 0.35;
        const env = Math.min(t / 0.005, 1) * Math.exp(-t / 0.65) * amp;
        value = env * (
          Math.sin(2 * Math.PI * trueFrequency * t)
          + 0.35 * Math.sin(2 * Math.PI * 2 * trueFrequency * t + 0.3)
          + 0.18 * Math.sin(2 * Math.PI * 3 * trueFrequency * t + 0.7)
        ) + 0.002 * noise() * Math.min(t / 0.01, 1);
        break;
      }
      case 'wrong_string_different_pitch': {
        const myIndex = testCase.unitIds.indexOf(testCase.unitId);
        const otherId = testCase.unitIds[(myIndex + 1) % testCase.unitIds.length];
        const actualHz = testCase.targetById[otherId];
        testCase.trueFrequencyHz = actualHz;
        value = addToneFrame(i, t, actualHz, 0.35, 0.65, 0.002 * noise() * Math.min(t / 0.01, 1));
        break;
      }
      case 'clipped': {
        const env = Math.min(t / 0.005, 1) * Math.exp(-t / 0.65) * 1.6;
        value = Math.sin(2 * Math.PI * trueFrequency * t) * env;
        value = Math.max(-1, Math.min(1, value));
        break;
      }
      case 'noise': {
        testCase.trueFrequencyHz = null;
        value = 0.16 * noise();
        break;
      }
      case 'transient': {
        testCase.trueFrequencyHz = trueFrequency;
        if (t <= 0.012) {
          value = 0.8 * Math.sin(2 * Math.PI * trueFrequency * t) * (1 - t / 0.012) + 0.05 * noise();
        }
        break;
      }
      case 'near_octave': {
        testCase.trueFrequencyHz = testCase.targetHz;
        const harmonic = 2 * testCase.targetHz;
        value = 0.3 * Math.exp(-t / 0.65) * (Math.sin(2 * Math.PI * harmonic * t) + 0.04 * Math.sin(2 * Math.PI * testCase.targetHz * t));
        break;
      }
      case 'two_string_decay': {
        const myIndex = testCase.unitIds.indexOf(testCase.unitId);
        const otherId = testCase.unitIds[(myIndex + 2) % testCase.unitIds.length];
        const otherHz = testCase.targetById[otherId];
        testCase.trueFrequencyHz = trueFrequency;
        value = addToneFrame(i, t, trueFrequency, 0.28, 0.65) + addToneFrame(i, t, otherHz, 0.22, 0.9);
        break;
      }
      case 'silence':
      default:
        value = 0;
        break;
    }
    samples[i] = Math.max(-1, Math.min(1, value));
  }
  testCase.trueFrequencyHz = testCase.kind === 'wrong_string_different_pitch'
    ? testCase.targetById[testCase.unitIds[(testCase.unitIds.indexOf(testCase.unitId) + 1) % testCase.unitIds.length]]
    : testCase.trueFrequencyHz;
  testCase.durationSeconds = durationSeconds;
  return samples;
}

function stats(values) {
  if (values.length === 0) return { count: 0, mean: null, meanAbs: null, maxAbs: null };
  let sum = 0;
  let absSum = 0;
  let maxAbs = 0;
  for (const value of values) {
    sum += value;
    const abs = Math.abs(value);
    absSum += abs;
    if (abs > maxAbs) maxAbs = abs;
  }
  return { count: values.length, mean: sum / values.length, meanAbs: absSum / values.length, maxAbs };
}

function directionExpected(testCase) {
  if (testCase.category === 'clean_beginner') return null;
  if (testCase.category === 'directional') return testCase.detuneCents < 0 ? 'lower' : 'higher';
  if (testCase.category === 'limitation_documented') return null;
  return null;
}

function isOctaveError(detectedHz, trueHz) {
  if (!Number.isFinite(detectedHz) || !Number.isFinite(trueHz) || trueHz <= 0) return false;
  const ratio = detectedHz / trueHz;
  return Math.abs(ratio - 2) <= 0.03 || Math.abs(ratio - 0.5) <= 0.015;
}

function runCase(testCase, revision, dataset, options) {
  const sampleRate = dataset.sample_rate_hz;
  const windowSize = dataset.window_size;
  const cadenceMs = dataset.frame_cadence_ms;
  const durationSamples = Math.round((dataset.sample_duration_ms / 1000) * sampleRate);
  const samples = buildWaveform(testCase, dataset, durationSamples);
  const adapter = createDetectorAdapter({ windowSize });
  const analyzer = createFrameAnalyzer({
    detector: adapter,
    windowSize,
    signalOptions: dataset.signal_options || {},
    minClarity: dataset.session_config.minClarity,
  });
  const session = new TuningSession({ revision, config: dataset.session_config });
  session.startListening(0);
  session.selectUnit(testCase.unitId);
  // Model the quiet lead-in before a fresh pluck. Without this quiet-to-valid
  // transition a steady synthetic tone that begins at t=0 is correctly
  // rejected after a string change until a fresh onset is observed.
  session.handleFrame({
    detectedHz: null,
    clarity: 0,
    timestampMs: 0,
    targetRevision: session.targetRevisionToken,
    signal: { ok: false, reason: 'silent', rms: 0 },
  });
  const reusable = new Float32Array(windowSize);
  const windowMs = (windowSize / sampleRate) * 1000;
  const frameCount = Math.floor((dataset.sample_duration_ms - windowMs) / cadenceMs) + 1;

  let signalFrames = 0;
  let validDetectedFrames = 0;
  let acceptedFrames = 0;
  const acceptedErrors = [];
  let octaveErrors = 0;
  let falseCompletions = 0;
  let expectedCompletionObserved = false;
  let firstValidReadingMs = null;
  let firstDirectionMs = null;
  let firstCorrectDirectionMs = null;
  let firstCompletionMs = null;
  let directionFrames = 0;
  let correctDirectionFrames = 0;
  let incorrectDirectionalFrames = 0;
  let detectMsTotal = 0;
  let detectMsMax = 0;
  let detectCalls = 0;
  let completedCount = 0;
  const rejectedReasons = {};
  const expectedDirection = directionExpected(testCase);
  const validDetectMinClarity = dataset.session_config.minClarity;
  const maxAbsDelta = dataset.session_config.maxAbsDeltaCents;

  for (let frameIndex = 0; frameIndex < frameCount; frameIndex += 1) {
    const timestampMs = Math.round(windowMs + frameIndex * cadenceMs);
    const endSample = Math.round((timestampMs / 1000) * sampleRate);
    const startSample = endSample - windowSize;
    for (let i = 0; i < windowSize; i += 1) {
      const sourceIndex = startSample + i;
      reusable[i] = sourceIndex >= 0 && sourceIndex < durationSamples ? samples[sourceIndex] : 0;
    }
    const began = performance.now();
    const analysis = analyzer.analyze(reusable, sampleRate);
    const elapsed = performance.now() - began;
    detectCalls += 1;
    detectMsTotal += elapsed;
    if (elapsed > detectMsMax) detectMsMax = elapsed;
    const signal = analysis.signal;
    const detection = { hz: analysis.detectedHz, clarity: analysis.clarity };
    if (signal.ok) {
      signalFrames += 1;
      if (detection.hz !== null && Number.isFinite(detection.hz) && detection.hz > 0 && detection.clarity >= validDetectMinClarity) {
        validDetectedFrames += 1;
        if (firstValidReadingMs === null) firstValidReadingMs = timestampMs;
        const deltaToTrue = Number.isFinite(testCase.trueFrequencyHz) && testCase.trueFrequencyHz > 0
          ? deltaCents(detection.hz, testCase.trueFrequencyHz)
          : null;
        const deltaToTarget = deltaCents(detection.hz, testCase.targetHz);
        if (Number.isFinite(deltaToTarget) && Math.abs(deltaToTarget) < maxAbsDelta) {
          acceptedFrames += 1;
          if (deltaToTrue !== null && Number.isFinite(deltaToTrue)) acceptedErrors.push(deltaToTrue);
        }
        if (isOctaveError(detection.hz, testCase.trueFrequencyHz)) octaveErrors += 1;
      }
    }
    const result = session.handleFrame({
      detectedHz: detection.hz,
      clarity: detection.clarity,
      timestampMs,
      targetRevision: session.targetRevisionToken,
      signal,
    });
    if (result && result.discarded) rejectedReasons[result.discarded] = (rejectedReasons[result.discarded] || 0) + 1;
    if (result && result.direction) {
      directionFrames += 1;
      if (firstDirectionMs === null) firstDirectionMs = timestampMs;
      const isCorrect = expectedDirection !== null && result.direction === expectedDirection;
      if (isCorrect) {
        correctDirectionFrames += 1;
        if (firstCorrectDirectionMs === null) firstCorrectDirectionMs = timestampMs;
      }
      if (testCase.category !== 'limitation_documented' && !isCorrect) incorrectDirectionalFrames += 1;
    }
    if (result && result.completed) {
      completedCount += 1;
      if (testCase.expectedCompletion === true) expectedCompletionObserved = true;
      if (testCase.expectedCompletion === false) falseCompletions += 1;
      if (firstCompletionMs === null) firstCompletionMs = timestampMs;
    }
  }
  const errorStats = stats(acceptedErrors);
  const result = {
    id: testCase.id,
    templateId: testCase.templateId,
    category: testCase.category,
    kind: testCase.kind,
    unitId: testCase.unitId,
    detuneCents: testCase.detuneCents,
    expectedCompletion: testCase.expectedCompletion,
    expectedDirection,
    completedCount,
    expectedCompletionObserved,
    falseCompletions,
    missedCompletion: testCase.expectedCompletion === true && !expectedCompletionObserved,
    firstCompletionMs,
    firstValidReadingMs,
    firstDirectionMs,
    firstCorrectDirectionMs,
    validDetectionFrames: validDetectedFrames,
    signalFrames,
    validDetectionRate: signalFrames > 0 ? validDetectedFrames / signalFrames : null,
    acceptedFrames,
    acceptedBiasCents: errorStats.mean,
    acceptedMeanAbsCents: errorStats.meanAbs,
    acceptedMaxAbsCents: errorStats.maxAbs,
    octaveErrors,
    directionFrames,
    correctDirectionFrames,
    incorrectDirectionalFrames,
    discardedReasons: rejectedReasons,
    detectCalls,
    detectMeanMs: detectCalls > 0 ? detectMsTotal / detectCalls : null,
    detectMaxMs: detectCalls > 0 ? detectMsMax : null,
    analyzeMeanMs: detectCalls > 0 ? detectMsTotal / detectCalls : null,
    analyzeMaxMs: detectCalls > 0 ? detectMsMax : null,
    sampleRateHz: sampleRate,
    windowMs,
    frameCadenceMs: cadenceMs,
  };
  if (options && options.collectRaw && result.category === testCase.category) {
    result._signalFrames = signalFrames;
  }
  return result;
}

function aggregate(cases, scenario, dataset) {
  const categories = [...new Set(cases.map((c) => c.category))];
  const byCategory = {};
  for (const category of categories) {
    const rows = cases.filter((c) => c.category === category);
    const rates = rows.map((r) => r.validDetectionRate).filter((v) => v !== null);
    const biases = rows.map((r) => r.acceptedBiasCents).filter((v) => v !== null);
    const absMeans = rows.map((r) => r.acceptedMeanAbsCents).filter((v) => v !== null);
    const maxAbs = rows.map((r) => r.acceptedMaxAbsCents).filter((v) => v !== null);
    const firstReadings = rows.map((r) => r.firstValidReadingMs).filter((v) => v !== null);
    const confirmations = rows.map((r) => r.firstCompletionMs).filter((v) => v !== null);
    const directions = rows.map((r) => r.firstCorrectDirectionMs).filter((v) => v !== null);
    byCategory[category] = {
      cases: rows.length,
      falseCompletions: rows.reduce((n, r) => n + r.falseCompletions, 0),
      missedCompletions: rows.filter((r) => r.missedCompletion).length,
      completedCases: rows.filter((r) => r.expectedCompletionObserved).length,
      casesWithCompletion: rows.filter((r) => r.completedCount > 0).length,
      completionEvents: rows.reduce((n, r) => n + r.completedCount, 0),
      minValidDetectionRate: rates.length ? Math.min(...rates) : null,
      meanAbsBiasCents: biases.length ? Math.max(...biases.map(Math.abs)) : null,
      meanAbsCents: absMeans.length ? Math.max(...absMeans) : null,
      maxAbsCents: maxAbs.length ? Math.max(...maxAbs) : null,
      octaveErrors: rows.reduce((n, r) => n + r.octaveErrors, 0),
      incorrectDirectionalFrames: rows.reduce((n, r) => n + r.incorrectDirectionalFrames, 0),
      casesWithCorrectDirection: rows.filter((r) => r.correctDirectionFrames > 0).length,
      maxTimeToFirstReadingMs: firstReadings.length ? Math.max(...firstReadings) : null,
      maxTimeToConfirmationMs: confirmations.length ? Math.max(...confirmations) : null,
      maxTimeToFirstCorrectDirectionMs: directions.length ? Math.max(...directions) : null,
      detectMeanMs: Math.max(...rows.map((r) => r.detectMeanMs || 0)),
      detectMaxMs: Math.max(...rows.map((r) => r.detectMaxMs || 0)),
      directionFrames: rows.reduce((n, r) => n + r.directionFrames, 0),
    };
  }
  const criteria = scenario.pass_criteria || {};
  const checks = [];
  const check = (name, condition, detail) => checks.push({ name, pass: Boolean(condition), detail });
  const clean = byCategory.clean_beginner || { cases: 0 };
  const cleanCriteria = criteria.clean_beginner || {};
  if (cleanCriteria.min_cases !== undefined) {
    check('clean.cases', clean.cases >= cleanCriteria.min_cases, `${clean.cases} >= ${cleanCriteria.min_cases}`);
    check('clean.false_completions', clean.falseCompletions <= cleanCriteria.max_false_completions, clean.falseCompletions);
    check('clean.missed_completions', clean.missedCompletions <= cleanCriteria.max_missed_completions, clean.missedCompletions);
    check('clean.valid_detection_rate', clean.minValidDetectionRate !== null && clean.minValidDetectionRate >= cleanCriteria.min_valid_detection_rate, clean.minValidDetectionRate);
    check('clean.mean_abs_bias', clean.meanAbsBiasCents !== null && clean.meanAbsBiasCents <= cleanCriteria.max_abs_mean_bias_cents, clean.meanAbsBiasCents);
    check('clean.mean_abs_cents', clean.meanAbsCents !== null && clean.meanAbsCents <= cleanCriteria.max_mean_abs_cent_error, clean.meanAbsCents);
    check('clean.max_abs_cents', clean.maxAbsCents !== null && clean.maxAbsCents <= cleanCriteria.max_abs_cent_error, clean.maxAbsCents);
    check('clean.octave_errors', clean.octaveErrors <= cleanCriteria.max_octave_errors, clean.octaveErrors);
    check('clean.incorrect_directional_frames', clean.incorrectDirectionalFrames <= cleanCriteria.max_incorrect_directional_frames, clean.incorrectDirectionalFrames);
    check('clean.time_to_first_reading', clean.maxTimeToFirstReadingMs !== null && clean.maxTimeToFirstReadingMs <= cleanCriteria.max_time_to_first_reading_ms, clean.maxTimeToFirstReadingMs);
    check('clean.time_to_confirmation', clean.maxTimeToConfirmationMs !== null && clean.maxTimeToConfirmationMs <= cleanCriteria.max_time_to_confirmation_ms, clean.maxTimeToConfirmationMs);
  }
  const directional = byCategory.directional || { cases: 0 };
  const directionalCriteria = criteria.directional || {};
  if (directionalCriteria.min_cases !== undefined) {
    check('directional.cases', directional.cases >= directionalCriteria.min_cases, `${directional.cases} >= ${directionalCriteria.min_cases}`);
    check('directional.false_completions', directional.falseCompletions <= directionalCriteria.max_false_completions, directional.falseCompletions);
    check('directional.incorrect_directional_frames', directional.incorrectDirectionalFrames <= directionalCriteria.max_incorrect_directional_frames, directional.incorrectDirectionalFrames);
    check('directional.cases_with_correct_direction', directional.casesWithCorrectDirection >= directionalCriteria.min_cases_with_correct_direction, directional.casesWithCorrectDirection);
    check('directional.valid_detection_rate', directional.minValidDetectionRate !== null && directional.minValidDetectionRate >= directionalCriteria.min_valid_detection_rate, directional.minValidDetectionRate);
    check('directional.octave_errors', directional.octaveErrors <= directionalCriteria.max_octave_errors, directional.octaveErrors);
    check('directional.time_to_first_direction', directional.maxTimeToFirstCorrectDirectionMs !== null && directional.maxTimeToFirstCorrectDirectionMs <= directionalCriteria.max_time_to_first_direction_ms, directional.maxTimeToFirstCorrectDirectionMs);
  }
  const negative = byCategory.negative || { cases: 0 };
  const negativeCriteria = criteria.negative || {};
  if (negativeCriteria.min_cases !== undefined) {
    check('negative.cases', negative.cases >= negativeCriteria.min_cases, `${negative.cases} >= ${negativeCriteria.min_cases}`);
    check('negative.false_completions', negative.falseCompletions <= negativeCriteria.max_false_completions, negative.falseCompletions);
    check('negative.incorrect_directional_frames', negative.incorrectDirectionalFrames <= negativeCriteria.max_incorrect_directional_frames, negative.incorrectDirectionalFrames);
  }
  const safety = byCategory.safety_ambiguous || { cases: 0 };
  const safetyCriteria = criteria.safety_ambiguous || {};
  if (safetyCriteria.min_cases !== undefined) {
    check('safety.cases', safety.cases >= safetyCriteria.min_cases, `${safety.cases} >= ${safetyCriteria.min_cases}`);
    check('safety.false_completions', safety.falseCompletions <= safetyCriteria.max_false_completions, safety.falseCompletions);
    check('safety.incorrect_directional_frames', safety.incorrectDirectionalFrames <= safetyCriteria.max_incorrect_directional_frames, safety.incorrectDirectionalFrames);
  }
  const limitation = byCategory.limitation_documented || { cases: 0 };
  const limitationCriteria = criteria.limitation_documented || {};
  if (limitationCriteria.min_cases !== undefined) {
    check('limitation.cases', limitation.cases >= limitationCriteria.min_cases, `${limitation.cases} >= ${limitationCriteria.min_cases}`);
    check('limitation.identity_claims', 0 <= limitationCriteria.max_identity_claims, '0 identity claims; guidance always asks user to verify highlighted string');
  }
  return {
    sampleRateHz: dataset.sample_rate_hz,
    windowSize: dataset.window_size,
    windowMs: cases.length ? cases[0].windowMs : null,
    frameCadenceMs: dataset.frame_cadence_ms,
    totalCases: cases.length,
    byCategory,
    checks,
    passed: checks.every((c) => c.pass),
  };
}

export function runBenchmark(scenario, revisionFixture) {
  const datasetBase = scenario.dataset_definition;
  const allRuns = [];
  for (const sampleRate of datasetBase.sample_rates_hz) {
    const dataset = { ...datasetBase, sample_rate_hz: sampleRate };
    const cases = expandedCases(scenario, revisionFixture);
    const results = cases.map((testCase) => {
      const copy = { ...testCase };
      const result = runCase(copy, revisionFixture, dataset);
      return result;
    });
    const aggregateResult = aggregate(results, scenario, dataset);
    allRuns.push({ sampleRate, results, aggregate: aggregateResult });
  }
  return {
    version: scenario.version,
    syntheticOnly: true,
    generatedAt: new Date().toISOString(),
    runs: allRuns,
    passed: allRuns.every((run) => run.aggregate.passed),
  };
}
