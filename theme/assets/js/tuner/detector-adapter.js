/**
 * Small detector adapter around pinned Pitchy + fft.js.
 *
 * The adapter consumes a reusable time-domain Float32Array window and the
 * actual AudioContext sample rate; it returns measured Hz and clarity only.
 * Signal quality, tuning state, stale-target handling and teardown belong to
 * separate modules.
 */

import { PitchDetector } from '../vendor/pitchy/index.js';

export const DEFAULT_DETECTOR_WINDOW = 2048;

export class PitchDetectorAdapter {
  constructor({ windowSize = DEFAULT_DETECTOR_WINDOW } = {}) {
    if (!Number.isInteger(windowSize) || windowSize < 64 || windowSize > 32768 || (windowSize & (windowSize - 1)) !== 0) {
      throw new RangeError('invalid_window_size');
    }
    this.windowSize = windowSize;
    this._detector = PitchDetector.forFloat32Array(windowSize);
  }

  /**
   * @param {Float32Array} samples reusable time-domain buffer of windowSize frames
   * @param {number} sampleRate actual AudioContext.sampleRate
   * @returns {{hz: number|null, clarity: number}}
   */
  detect(samples, sampleRate) {
    if (!(samples instanceof Float32Array)) {
      throw new TypeError('samples_must_be_float32array');
    }
    if (samples.length !== this.windowSize) {
      throw new RangeError('sample_length_mismatch');
    }
    if (typeof sampleRate !== 'number' || !Number.isFinite(sampleRate) || sampleRate <= 0) {
      throw new RangeError('invalid_sample_rate');
    }
    const [rawHz, rawClarity] = this._detector.findPitch(samples, sampleRate);
    const clarity = Number.isFinite(rawClarity) ? rawClarity : 0;
    if (!Number.isFinite(rawHz) || rawHz <= 0) {
      return { hz: null, clarity };
    }
    return { hz: rawHz, clarity };
  }
}

export function createDetectorAdapter(options = {}) {
  return new PitchDetectorAdapter(options);
}
