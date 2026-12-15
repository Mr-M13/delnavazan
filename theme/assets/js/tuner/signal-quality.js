/**
 * Signal-level checks, deliberately separate from pitch detection and tuning
 * state. Thresholds are draft performance defaults to verify in the Phase 1
 * harness; they are configurable and never replace teacher-approved data.
 */

export const DEFAULT_SIGNAL_OPTIONS = Object.freeze({
  minRms: 0.005,
  clipThreshold: 0.99,
  maxClippedRatio: 0.02,
});

export function analyzeSignal(samples, options = {}) {
  const config = { ...DEFAULT_SIGNAL_OPTIONS, ...options };
  const length = samples && typeof samples.length === 'number' ? samples.length : 0;
  if (length === 0) {
    return { ok: false, reason: 'empty', rms: 0, peak: 0, clippedRatio: 0 };
  }

  let sumSquares = 0;
  let peak = 0;
  let clipped = 0;
  for (let i = 0; i < length; i += 1) {
    const sample = samples[i];
    if (typeof sample !== 'number' || !Number.isFinite(sample)) {
      return { ok: false, reason: 'invalid', rms: 0, peak: 0, clippedRatio: 0 };
    }
    const absolute = Math.abs(sample);
    if (absolute > peak) peak = absolute;
    if (absolute >= config.clipThreshold) clipped += 1;
    sumSquares += sample * sample;
  }

  const rms = Math.sqrt(sumSquares / length);
  const clippedRatio = clipped / length;
  if (peak === 0 || rms < 1e-5) {
    return { ok: false, reason: 'silent', rms, peak, clippedRatio };
  }
  if (rms < config.minRms) {
    return { ok: false, reason: 'weak', rms, peak, clippedRatio };
  }
  if (clippedRatio > config.maxClippedRatio) {
    return { ok: false, reason: 'clipped', rms, peak, clippedRatio };
  }
  return { ok: true, reason: 'ok', rms, peak, clippedRatio };
}
