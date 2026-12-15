import test from 'node:test';
import assert from 'node:assert/strict';
import { createDetectorAdapter } from '../../../theme/assets/js/tuner/detector-adapter.js';
import { createFrameAnalyzer } from '../../../theme/assets/js/tuner/frame-analyzer.js';
import { deltaCents } from '../../../theme/assets/js/tuner/tuning-math.js';

function waveform(sampleRate, parts, frames = 4096) {
  const samples = new Float32Array(frames);
  for (let i = 0; i < frames; i += 1) {
    const t = i / sampleRate;
    let value = 0;
    for (const [frequency, amplitude] of parts) {
      value += amplitude * Math.sin(2 * Math.PI * frequency * t);
    }
    samples[i] = value * 0.5;
  }
  return samples;
}

test('shared analyzer checks spectral peaks against the measured fundamental, not the tuner target', () => {
  const sampleRate = 48000;
  const measured = 277.182631; // ~C#4, 100 cents above C4 261.6256
  const detector = createDetectorAdapter({ windowSize: 4096 });
  const analyzer = createFrameAnalyzer({ detector, windowSize: 4096 });
  const clean = waveform(sampleRate, [[measured, 1], [measured * 2, 0.3], [measured * 3, 0.15]]);
  const result = analyzer.analyze(clean, sampleRate);
  assert.equal(result.skipped, false);
  assert.equal(result.quality, 'ok');
  assert.equal(result.signal.ok, true);
  assert.equal(result.mixed, false);
  assert.equal(result.spectral.mixed, false);
  // Measured pitch is close to the real input; target comparison happens later.
  assert.ok(Math.abs(deltaCents(result.detectedHz, measured)) < 5);
  assert.ok(Math.abs(result.detectedHz - 261.6256) > 5);
  assert.ok(result.clarity >= 0.75);
});

test('benchmark regression: a clean tone 100 cents away from a selected target is not flagged mixed', () => {
  const sampleRate = 48000;
  const target = 261.6255653005986;
  const offset = target * (2 ** (100 / 1200));
  const analyzer = createFrameAnalyzer({
    detector: createDetectorAdapter({ windowSize: 4096 }),
    windowSize: 4096,
  });
  for (const hz of [target, target * (2 ** (-100 / 1200)), offset]) {
    const samples = waveform(sampleRate, [[hz, 1], [hz * 2, 0.35], [hz * 3, 0.15]]);
    const result = analyzer.analyze(samples, sampleRate);
    assert.equal(result.quality, 'ok', `target-relative frequency ${hz}`);
    assert.equal(result.signal.ok, true);
    assert.equal(result.mixed, false);
  }
});

test('unrelated second string is rejected as mixed using the measured fundamental', () => {
  const sampleRate = 48000;
  const c4 = 261.6256;
  const d4 = 293.6648;
  const samples = waveform(sampleRate, [[c4, 0.28], [d4, 0.22]]);
  const analyzer = createFrameAnalyzer({
    detector: createDetectorAdapter({ windowSize: 4096 }),
    windowSize: 4096,
  });
  const result = analyzer.analyze(samples, sampleRate);
  assert.equal(result.signal.ok, false);
  assert.equal(['ambiguous', 'mixed'].includes(result.quality), true);
  assert.equal(['ambiguous', 'mixed'].includes(result.signal.reason), true);
  if (result.quality === 'mixed') {
    assert.equal(result.mixed, true);
    assert.ok(result.spectral.unrelatedPeaks.some((peak) => Math.abs(peak.frequencyHz - d4) < 10));
  }
});

test('weak, clipped, silent and invalid frames fail closed before pitch detection', () => {
  let detectCalls = 0;
  const detector = {
    detect() {
      detectCalls += 1;
      return { hz: 440, clarity: 1 };
    },
  };
  const analyzer = createFrameAnalyzer({ detector, windowSize: 4096 });
  const silent = new Float32Array(4096);
  const weak = new Float32Array(4096).fill(0.0005);
  const clipped = new Float32Array(4096).fill(1.5);
  for (const [samples, reason] of [[silent, 'silent'], [weak, 'weak'], [clipped, 'clipped']]) {
    const result = analyzer.analyze(samples, 48000);
    assert.equal(result.signal.ok, false);
    assert.equal(result.quality, reason);
    assert.equal(result.detectedHz, null);
    assert.equal(result.spectral, null);
  }
  assert.equal(detectCalls, 0);
  const wrongLength = analyzer.analyze(new Float32Array(512), 48000);
  assert.equal(wrongLength.quality, 'invalid_frame');
  const badRate = analyzer.analyze(new Float32Array(4096), 0);
  assert.equal(badRate.quality, 'invalid_frame');
  assert.equal(analyzer.analyze(new Float32Array(4096), 48000, { skip: true, skipReason: 'settling' }).quality, 'skipped');
  assert.equal(analyzer.analyze(new Float32Array(4096), 48000, { skip: true }).skipped, true);
  assert.equal(detectCalls, 0);
});

test('low clarity or missing pitch is ambiguous and skips spectral scoring; detector errors fail closed', () => {
  const sampleRate = 48000;
  const samples = waveform(sampleRate, [[440, 1]]);
  let spectralRelevantCalled = false;
  const lowClarity = createFrameAnalyzer({ detector: { detect: () => ({ hz: 440, clarity: 0.2 }) }, windowSize: 4096 });
  const low = lowClarity.analyze(samples, sampleRate);
  assert.equal(low.quality, 'ambiguous');
  assert.equal(low.signal.ok, false);
  assert.equal(low.signal.reason, 'ambiguous');
  assert.equal(low.detectedHz, 440);
  assert.equal(low.spectral, null);
  const noPitch = createFrameAnalyzer({ detector: { detect: () => ({ hz: null, clarity: 0 }) }, windowSize: 4096 });
  const none = noPitch.analyze(samples, sampleRate);
  assert.equal(none.quality, 'ambiguous');
  assert.equal(none.spectral, null);
  const throwing = createFrameAnalyzer({ detector: { detect: () => { throw new Error('boom'); } }, windowSize: 4096 });
  const failed = throwing.analyze(samples, sampleRate);
  assert.equal(failed.quality, 'detector_error');
  assert.equal(failed.signal.ok, false);
  assert.equal(failed.signal.reason, 'ambiguous');
  assert.equal(failed.detectedHz, null);
  assert.equal(spectralRelevantCalled, false);
});

test('detector receives the reusable buffer and actual sample rate; analyzer validates options', () => {
  let seen = null;
  const detector = {
    detect(buffer, rate) {
      seen = [buffer, rate];
      return { hz: 440, clarity: 1 };
    },
  };
  const analyzer = createFrameAnalyzer({ detector, windowSize: 4096 });
  const samples = waveform(44100, [[440, 1]]);
  const result = analyzer.analyze(samples, 44100);
  assert.equal(seen[0], samples);
  assert.equal(seen[1], 44100);
  assert.equal(result.detectedHz, 440);
  assert.throws(() => createFrameAnalyzer({}), (error) => error instanceof TypeError);
  assert.throws(() => createFrameAnalyzer({ detector, windowSize: 1000 }), (error) => error instanceof RangeError);
  assert.throws(() => createFrameAnalyzer({ detector, windowSize: 4096, minClarity: 0 }), (error) => error instanceof RangeError);
});
