/**
 * Shared per-frame pitch analysis for the DelKook tuner.
 *
 * Order: signal level/clipping screen -> fundamental estimate -> clarity
 * validation -> spectral peaks checked against the MEASURED fundamental.
 * The selected target is intentionally not an input: comparing pitch against
 * target, approved bounds and octave ambiguity belongs to TuningSession.
 * Conservative handling rejects ambiguous/low-clarity frames before spectral
 * scoring so a noisy mixed signal can never pass as single-tone guidance.
 */

import { analyzeSignal, DEFAULT_SIGNAL_OPTIONS } from './signal-quality.js';
import { analyzeSpectralPeaks } from './spectral-check.js';

export const DEFAULT_FRAME_ANALYSIS_OPTIONS = Object.freeze({
  minClarity: 0.75,
  minFrequency: 40,
  harmonicToleranceRatio: 0.035,
});

function invalidSignal(reason, extra = {}) {
  return { ok: false, reason, rms: 0, peak: 0, clippedRatio: 0, ...extra };
}

export function createFrameAnalyzer({
  detector,
  windowSize,
  signalOptions = {},
  spectralOptions = {},
  minClarity = DEFAULT_FRAME_ANALYSIS_OPTIONS.minClarity,
} = {}) {
  if (!detector || typeof detector.detect !== 'function') {
    throw new TypeError('detector_required');
  }
  if (!Number.isInteger(windowSize) || windowSize < 64 || windowSize > 32768 || (windowSize & (windowSize - 1)) !== 0) {
    throw new RangeError('invalid_window_size');
  }
  if (typeof minClarity !== 'number' || !Number.isFinite(minClarity) || minClarity <= 0 || minClarity > 1) {
    throw new RangeError('invalid_min_clarity');
  }
  const resolvedSignalOptions = { ...DEFAULT_SIGNAL_OPTIONS, ...signalOptions };
  const resolvedSpectralOptions = {
    minFrequency: DEFAULT_FRAME_ANALYSIS_OPTIONS.minFrequency,
    harmonicToleranceRatio: DEFAULT_FRAME_ANALYSIS_OPTIONS.harmonicToleranceRatio,
    ...spectralOptions,
  };

  function analyze(samples, sampleRate, { skip = false, skipReason = null } = {}) {
    if (skip) {
      return {
        skipped: true,
        skipReason: skipReason || 'playback_suppressed',
        quality: 'skipped',
        signal: null,
        detection: null,
        detectedHz: null,
        clarity: 0,
        spectral: null,
        mixed: false,
      };
    }
    if (!(samples instanceof Float32Array) || samples.length !== windowSize) {
      return {
        skipped: false,
        quality: 'invalid_frame',
        signal: invalidSignal('invalid_frame'),
        detection: null,
        detectedHz: null,
        clarity: 0,
        spectral: null,
        mixed: false,
      };
    }
    if (typeof sampleRate !== 'number' || !Number.isFinite(sampleRate) || sampleRate <= 0) {
      return {
        skipped: false,
        quality: 'invalid_frame',
        signal: invalidSignal('invalid_frame'),
        detection: null,
        detectedHz: null,
        clarity: 0,
        spectral: null,
        mixed: false,
      };
    }

    const signal = analyzeSignal(samples, resolvedSignalOptions);
    if (!signal.ok) {
      return {
        skipped: false,
        quality: signal.reason || 'signal_rejected',
        signal,
        detection: { hz: null, clarity: 0 },
        detectedHz: null,
        clarity: 0,
        spectral: null,
        mixed: false,
      };
    }

    let detection;
    try {
      detection = detector.detect(samples, sampleRate);
    } catch {
      return {
        skipped: false,
        quality: 'detector_error',
        signal: invalidSignal('ambiguous', { rms: signal.rms, peak: signal.peak, clippedRatio: signal.clippedRatio }),
        detection: null,
        detectedHz: null,
        clarity: 0,
        spectral: null,
        mixed: false,
      };
    }
    const hz = detection && typeof detection.hz === 'number' && Number.isFinite(detection.hz) && detection.hz > 0
      ? detection.hz
      : null;
    const clarity = detection && typeof detection.clarity === 'number' && Number.isFinite(detection.clarity)
      ? detection.clarity
      : 0;

    if (hz === null || clarity < minClarity) {
      // Without a reliable measured fundamental, spectral scoring cannot be
      // trusted. Fail closed as an ambiguous signal requiring quiet reset.
      return {
        skipped: false,
        quality: 'ambiguous',
        signal: invalidSignal('ambiguous', {
          rms: signal.rms,
          peak: signal.peak,
          clippedRatio: signal.clippedRatio,
          clarity,
        }),
        detection: { hz, clarity },
        detectedHz: hz,
        clarity,
        spectral: null,
        mixed: false,
      };
    }

    const spectral = analyzeSpectralPeaks(samples, sampleRate, hz, resolvedSpectralOptions);
    if (spectral.mixed) {
      return {
        skipped: false,
        quality: 'mixed',
        signal: invalidSignal('mixed', {
          rms: signal.rms,
          peak: signal.peak,
          clippedRatio: signal.clippedRatio,
          unrelatedPeaks: spectral.unrelatedPeaks,
        }),
        detection: { hz, clarity },
        detectedHz: hz,
        clarity,
        spectral,
        mixed: true,
      };
    }

    return {
      skipped: false,
      quality: 'ok',
      signal,
      detection: { hz, clarity },
      detectedHz: hz,
      clarity,
      spectral,
      mixed: false,
    };
  }

  return Object.freeze({ windowSize, minClarity, analyze });
}
