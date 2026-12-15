/**
 * Reference-tone playback using the browser-native Web Audio API.
 *
 * Owns its own AudioContext lazily and is independent of microphone permission
 * and capture. Only one tone can play at a time; a new request or stop cleanly
 * silences the previous oscillator. No Tone.js or other dependency is used.
 */

export class ReferenceToneError extends Error {
  constructor(code) {
    super(code);
    this.name = 'ReferenceToneError';
    this.code = code;
  }
}

export class ReferenceTonePlayer {
  constructor({
    AudioContextClass = globalThis.AudioContext || globalThis.webkitAudioContext || null,
    masterGain = 0.12,
    durationMs = 900,
    attackMs = 20,
    releaseMs = 80,
    onStateChange = () => {},
    onError = () => {},
  } = {}) {
    this.AudioContextClass = AudioContextClass;
    this.masterGain = masterGain;
    this.durationMs = durationMs;
    this.attackMs = attackMs;
    this.releaseMs = releaseMs;
    this.onStateChange = onStateChange;
    this.onError = onError;
    this.state = 'idle';
    this._context = null;
    this._current = null;
    this._generation = 0;
  }

  _emit(state) {
    this.state = state;
    this.onStateChange({ state });
  }

  _ensureContext() {
    if (this._context) return this._context;
    if (typeof this.AudioContextClass !== 'function') {
      throw new ReferenceToneError('unsupported');
    }
    this._context = new this.AudioContextClass({ latencyHint: 'interactive' });
    return this._context;
  }

  async play(frequencyHz) {
    if (typeof frequencyHz !== 'number' || !Number.isFinite(frequencyHz) || frequencyHz < 20 || frequencyHz > 20000) {
      const error = new ReferenceToneError('invalid_frequency');
      this.onError({ code: error.code });
      throw error;
    }
    this.stop('replaced');
    const generation = ++this._generation;
    let context;
    try {
      context = this._ensureContext();
      if (context.state === 'suspended' && typeof context.resume === 'function') {
        await context.resume();
      }
    } catch (error) {
      if (error instanceof ReferenceToneError) {
        this.onError({ code: error.code });
        throw error;
      }
      const code = error && error.name === 'NotAllowedError' ? 'resume_not_allowed' : 'context_suspended';
      const wrapped = new ReferenceToneError(code);
      this.onError({ code });
      throw wrapped;
    }
    if (generation !== this._generation) {
      return { stopped: true, stale: true };
    }
    if (!context || context.state !== 'running') {
      const error = new ReferenceToneError('context_suspended');
      this.onError({ code: error.code });
      throw error;
    }

    const now = context.currentTime;
    const attack = this.attackMs / 1000;
    const sustain = this.durationMs / 1000;
    const release = this.releaseMs / 1000;
    const oscillator = context.createOscillator();
    const gain = context.createGain();
    oscillator.type = 'sine';
    oscillator.frequency.setValueAtTime(frequencyHz, now);
    gain.gain.setValueAtTime(0, now);
    gain.gain.linearRampToValueAtTime(this.masterGain, now + attack);
    gain.gain.setValueAtTime(this.masterGain, now + attack + sustain);
    gain.gain.linearRampToValueAtTime(0, now + attack + sustain + release);
    oscillator.connect(gain);
    gain.connect(context.destination);

    return new Promise((resolve) => {
      const tone = { oscillator, gain, generation, finished: false, resolve };
      this._current = tone;
      this._emit('playing');
      const finish = () => {
        if (tone.finished) return;
        tone.finished = true;
        try { oscillator.disconnect(); } catch { /* ignore */ }
        try { gain.disconnect(); } catch { /* ignore */ }
        if (this._current === tone) {
          this._current = null;
          this._emit('idle');
        }
        resolve({ stopped: false, finished: true });
      };
      oscillator.onended = finish;
      try {
        oscillator.start(now);
        oscillator.stop(now + attack + sustain + release + 0.02);
      } catch (error) {
        finish();
        this.onError({ code: 'unavailable' });
        return;
      }
    });
  }

  stop(reason = 'user') {
    this._generation += 1;
    const tone = this._current;
    this._current = null;
    if (tone && !tone.finished) {
      tone.finished = true;
      try { tone.oscillator.onended = null; } catch { /* ignore */ }
      try { tone.oscillator.stop(); } catch { /* already stopped */ }
      try { tone.oscillator.disconnect(); } catch { /* ignore */ }
      try { tone.gain.disconnect(); } catch { /* ignore */ }
      try { tone.resolve({ stopped: true, finished: false, reason }); } catch { /* ignore */ }
    }
    if (this.state !== 'idle') this._emit('idle');
    return { ok: true, state: 'idle', reason };
  }

  isPlaying() {
    return Boolean(this._current);
  }

  attachLifecycle(win = globalThis.window, doc = globalThis.document) {
    if (!win || typeof win.addEventListener !== 'function' || !doc || typeof doc.addEventListener !== 'function') {
      return () => {};
    }
    const onPageHide = () => this.stop('pagehide');
    const onVisibility = () => {
      if (doc.visibilityState === 'hidden' || doc.hidden === true) this.stop('background');
    };
    const onFreeze = () => this.stop('freeze');
    win.addEventListener('pagehide', onPageHide);
    doc.addEventListener('visibilitychange', onVisibility);
    doc.addEventListener('freeze', onFreeze);
    return () => {
      win.removeEventListener('pagehide', onPageHide);
      doc.removeEventListener('visibilitychange', onVisibility);
      doc.removeEventListener('freeze', onFreeze);
    };
  }

  async dispose() {
    this.stop('dispose');
    const context = this._context;
    this._context = null;
    if (context && typeof context.close === 'function') {
      try {
        const result = context.close();
        if (result && typeof result.catch === 'function') await result.catch(() => {});
      } catch { /* ignore */ }
    }
  }
}
