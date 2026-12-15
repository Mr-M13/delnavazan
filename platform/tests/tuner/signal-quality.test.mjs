import test from 'node:test';
import assert from 'node:assert/strict';
import { analyzeSignal } from '../../../theme/assets/js/tuner/signal-quality.js';

function sine(frames, amplitude) {
  const samples = new Float32Array(frames);
  for (let i = 0; i < frames; i += 1) {
    samples[i] = amplitude * Math.sin((2 * Math.PI * 440 * i) / 48000);
  }
  return samples;
}

test('signal quality distinguishes silence, weak, clipped and valid signals', () => {
  assert.equal(analyzeSignal(new Float32Array(2048)).reason, 'silent');
  assert.equal(analyzeSignal(sine(2048, 0.002)).reason, 'weak');
  assert.equal(analyzeSignal(sine(2048, 1.2)).reason, 'clipped');
  const ok = analyzeSignal(sine(2048, 0.25));
  assert.equal(ok.ok, true);
  assert.equal(ok.reason, 'ok');
  assert.ok(ok.rms > 0.15 && ok.rms < 0.2);
  assert.ok(ok.peak > 0.24 && ok.peak <= 0.25);
  assert.equal(ok.clippedRatio, 0);
});

test('signal quality rejects empty and non-finite buffers', () => {
  assert.equal(analyzeSignal(new Float32Array(0)).reason, 'empty');
  assert.equal(analyzeSignal(null).reason, 'empty');
  const bad = sine(2048, 0.2);
  bad[10] = NaN;
  assert.equal(analyzeSignal(bad).reason, 'invalid');
});

test('thresholds are configurable', () => {
  const weak = sine(2048, 0.02);
  assert.equal(analyzeSignal(weak).ok, true);
  assert.equal(analyzeSignal(weak, { minRms: 0.05 }).reason, 'weak');
});
