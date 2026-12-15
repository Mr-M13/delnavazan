/**
 * Signal-level spectral ambiguity check using the self-hosted fft.js graph.
 *
 * Flags a strong spectral peak that is not a harmonic of the detected
 * fundamental (for example a second, unrelated string sounding at once).
 * This is deliberately separate from pitch detection and tuning state. It is
 * a conservative safety check, not a polyphonic pitch detector.
 */

import FFT from '../vendor/pitchy/fft.js';

export const DEFAULT_SPECTRAL_OPTIONS = Object.freeze({
  peakRelativeThreshold: 0.12,
  harmonicToleranceRatio: 0.035,
  minFrequencyHz: 40,
});

function nextLowerPowerOfTwo(length) {
  let size = 1;
  while (size * 2 <= length) size *= 2;
  return size;
}

function isHarmonicOf(frequencyHz, fundamentalHz, toleranceRatio) {
  if (!Number.isFinite(fundamentalHz) || fundamentalHz <= 0) return false;
  const ratio = frequencyHz / fundamentalHz;
  const nearest = Math.round(ratio);
  if (nearest < 1) return false;
  return Math.abs(ratio - nearest) <= toleranceRatio * nearest;
}

export function analyzeSpectralPeaks(samples, sampleRate, fundamentalHz, options = {}) {
  const config = { ...DEFAULT_SPECTRAL_OPTIONS, ...options };
  if (!samples || typeof samples.length !== 'number') return { mixed: false, reason: 'empty', peaks: [], unrelatedPeaks: [] };
  if (!Number.isFinite(sampleRate) || sampleRate <= 0) throw new RangeError('invalid_sample_rate');
  const fftSize = nextLowerPowerOfTwo(samples.length);
  if (fftSize < 256) return { mixed: false, reason: 'window_too_small', peaks: [], unrelatedPeaks: [] };

  const input = new Array(fftSize);
  for (let i = 0; i < fftSize; i += 1) {
    const sample = samples[i];
    const window = 0.5 * (1 - Math.cos((2 * Math.PI * i) / (fftSize - 1)));
    input[i] = Number.isFinite(sample) ? sample * window : 0;
  }
  const fft = new FFT(fftSize);
  const output = fft.createComplexArray();
  fft.realTransform(output, input);
  fft.completeSpectrum(output);

  const binCount = fftSize / 2;
  const magnitudes = new Float64Array(binCount + 1);
  let maxMagnitude = 0;
  for (let k = 1; k <= binCount; k += 1) {
    const re = output[2 * k];
    const im = output[2 * k + 1];
    const magnitude = Math.sqrt(re * re + im * im);
    magnitudes[k] = magnitude;
    if (magnitude > maxMagnitude) maxMagnitude = magnitude;
  }
  if (maxMagnitude <= 0) return { mixed: false, reason: 'empty', peaks: [], unrelatedPeaks: [] };

  const peaks = [];
  const frequencyPerBin = sampleRate / fftSize;
  const threshold = maxMagnitude * config.peakRelativeThreshold;
  for (let k = 2; k < binCount; k += 1) {
    if (magnitudes[k] >= threshold && magnitudes[k] > magnitudes[k - 1] && magnitudes[k] >= magnitudes[k + 1]) {
      // Parabolic interpolation around the peak bin keeps harmonic matching
      // accurate even when a tone is not bin-centred.
      const left = magnitudes[k - 1];
      const center = magnitudes[k];
      const right = magnitudes[k + 1];
      const denominator = left - 2 * center + right;
      const rawOffset = Math.abs(denominator) > 1e-12 ? 0.5 * (left - right) / denominator : 0;
      const offset = Math.max(-0.5, Math.min(0.5, rawOffset));
      const frequencyHz = (k + offset) * frequencyPerBin;
      if (frequencyHz >= config.minFrequencyHz) {
        peaks.push({ frequencyHz, magnitude: center / maxMagnitude });
      }
    }
  }
  peaks.sort((a, b) => b.magnitude - a.magnitude);
  const topPeaks = peaks.slice(0, 8);
  const unrelatedPeaks = topPeaks.filter((peak) => !isHarmonicOf(peak.frequencyHz, fundamentalHz, config.harmonicToleranceRatio));
  return {
    mixed: unrelatedPeaks.length > 0,
    reason: unrelatedPeaks.length > 0 ? 'mixed' : 'ok',
    peaks: topPeaks,
    unrelatedPeaks,
  };
}
