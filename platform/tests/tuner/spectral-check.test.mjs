import test from 'node:test';
import assert from 'node:assert/strict';
import { analyzeSpectralPeaks } from '../../../theme/assets/js/tuner/spectral-check.js';

function waveform(sampleRate, parts, frames = 4096) {
  const samples = new Float32Array(frames);
  for (let i = 0; i < frames; i += 1) {
    const t = i / sampleRate;
    let value = 0;
    for (const [frequency, amplitude] of parts) {
      value += amplitude * Math.sin(2 * Math.PI * frequency * t);
    }
    samples[i] = value;
  }
  return samples;
}

test('clean harmonic tone is not flagged as mixed', () => {
  const samples = waveform(48000, [[261.6256, 1], [523.2511, 0.35], [784.8767, 0.18]]);
  const result = analyzeSpectralPeaks(samples, 48000, 261.6256);
  assert.equal(result.mixed, false);
  assert.equal(result.unrelatedPeaks.length, 0);
  assert.ok(result.peaks.length >= 2);
});

test('two unrelated strings are flagged as mixed with the 4096-sample window', () => {
  const samples = waveform(48000, [[261.6256, 0.28], [293.6648, 0.22]], 4096);
  const result = analyzeSpectralPeaks(samples, 48000, 261.6256);
  assert.equal(result.mixed, true);
  assert.equal(result.reason, 'mixed');
  assert.ok(result.unrelatedPeaks.some((peak) => Math.abs(peak.frequencyHz - 293.6648) < 8));
});

test('two distant strings are flagged as mixed even with the shorter window', () => {
  const samples = waveform(48000, [[261.6256, 0.28], [196.0, 0.22]], 2048);
  const result = analyzeSpectralPeaks(samples, 48000, 261.6256);
  assert.equal(result.mixed, true);
  assert.ok(result.unrelatedPeaks.some((peak) => Math.abs(peak.frequencyHz - 196.0) < 12));
});

test('silence and invalid sample rate are handled explicitly', () => {
  const empty = analyzeSpectralPeaks(new Float32Array(2048), 48000, 261.6256);
  assert.equal(empty.mixed, false);
  assert.equal(empty.reason, 'empty');
  assert.throws(() => analyzeSpectralPeaks(new Float32Array(2048), 0, 261.6256), (error) => error.name === 'RangeError');
  assert.equal(analyzeSpectralPeaks(new Float32Array(64), 48000, 261.6256).reason, 'window_too_small');
});
