import test from 'node:test';
import assert from 'node:assert/strict';
import { PitchDetectorAdapter, createDetectorAdapter } from '../../../theme/assets/js/tuner/detector-adapter.js';

function sine(frequency, sampleRate, frames = 2048, amplitude = 0.5) {
  const samples = new Float32Array(frames);
  for (let i = 0; i < frames; i += 1) {
    samples[i] = amplitude * Math.sin((2 * Math.PI * frequency * i) / sampleRate);
  }
  return samples;
}

test('adapter detects clean synthetic sine frequencies at actual sample rates', () => {
  const adapter = createDetectorAdapter({ windowSize: 2048 });
  for (const sampleRate of [44100, 48000]) {
    for (const frequency of [196, 261.6255653, 293.6647679, 440]) {
      const result = adapter.detect(sine(frequency, sampleRate), sampleRate);
      assert.ok(result.hz !== null, `${frequency} @ ${sampleRate}`);
      assert.ok(Math.abs(1200 * Math.log2(result.hz / frequency)) < 5, `${frequency} @ ${sampleRate} got ${result.hz}`);
      assert.ok(result.clarity > 0.8, `clarity for ${frequency} @ ${sampleRate}: ${result.clarity}`);
    }
  }
});

test('adapter validates window, buffer type/length and sample rate', () => {
  assert.throws(() => new PitchDetectorAdapter({ windowSize: 1000 }), (error) => error.name === 'RangeError');
  assert.throws(() => new PitchDetectorAdapter({ windowSize: 32 }), (error) => error.name === 'RangeError');
  const adapter = new PitchDetectorAdapter({ windowSize: 1024 });
  assert.throws(() => adapter.detect([], 48000), (error) => error.message === 'samples_must_be_float32array');
  assert.throws(() => adapter.detect(new Float32Array(2048), 48000), (error) => error.message === 'sample_length_mismatch');
  assert.throws(() => adapter.detect(new Float32Array(1024), 0), (error) => error.message === 'invalid_sample_rate');
  assert.throws(() => adapter.detect(new Float32Array(1024), NaN), (error) => error.message === 'invalid_sample_rate');
});

test('silent buffer produces no pitch without throwing', () => {
  const adapter = new PitchDetectorAdapter({ windowSize: 2048 });
  const result = adapter.detect(new Float32Array(2048), 48000);
  assert.equal(result.hz, null);
  assert.ok(Number.isFinite(result.clarity));
});

test('reusable buffer can be overwritten between detections', () => {
  const adapter = new PitchDetectorAdapter({ windowSize: 2048 });
  const buffer = new Float32Array(2048);
  const write = (frequency) => {
    for (let i = 0; i < buffer.length; i += 1) {
      buffer[i] = 0.4 * Math.sin((2 * Math.PI * frequency * i) / 48000);
    }
  };
  write(220);
  const first = adapter.detect(buffer, 48000);
  write(440);
  const second = adapter.detect(buffer, 48000);
  assert.ok(Math.abs(1200 * Math.log2(first.hz / 220)) < 5);
  assert.ok(Math.abs(1200 * Math.log2(second.hz / 440)) < 5);
});
