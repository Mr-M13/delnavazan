/**
 * Microphone capture controller for the DelKook tuner.
 *
 * Owns start/stop lifecycle, permissions, AudioContext, AnalyserNode,
 * reusable time-domain buffer and teardown. It never connects microphone input
 * to audio output. The DOM/UI is not touched here; dependencies are injected
 * so the lifecycle can be tested without a device or browser.
 */

export const CAPTURE_STATES = Object.freeze({
  IDLE: 'idle',
  REQUESTING_PERMISSION: 'requesting_permission',
  LISTENING: 'listening',
  INTERRUPTED: 'interrupted',
  DENIED: 'denied',
  NO_DEVICE: 'no_device',
  DEVICE_BUSY: 'device_busy',
  SUSPENDED: 'suspended',
  INSECURE_CONTEXT: 'insecure_context',
  UNAVAILABLE: 'unavailable',
});

function mapCaptureError(error) {
  const name = error && error.name ? error.name : '';
  if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || name === 'PermissionDismissedError') {
    return 'permission_denied';
  }
  if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') {
    return 'no_device';
  }
  if (name === 'NotReadableError' || name === 'TrackStartError') {
    return 'device_busy';
  }
  if (name === 'SecurityError') {
    return 'insecure_context';
  }
  return 'unavailable';
}

function stateForError(code) {
  switch (code) {
    case 'permission_denied':
      return CAPTURE_STATES.DENIED;
    case 'no_device':
      return CAPTURE_STATES.NO_DEVICE;
    case 'device_busy':
      return CAPTURE_STATES.DEVICE_BUSY;
    case 'insecure_context':
      return CAPTURE_STATES.INSECURE_CONTEXT;
    case 'context_suspended':
      return CAPTURE_STATES.SUSPENDED;
    default:
      return CAPTURE_STATES.UNAVAILABLE;
  }
}

function stopTracksOf(stream) {
  if (!stream || typeof stream.getTracks !== 'function') return;
  for (const track of stream.getTracks()) {
    try {
      if (track && typeof track.stop === 'function') track.stop();
    } catch {
      // Teardown must be idempotent and best-effort.
    }
  }
}

export class CaptureController {
  constructor({
    mediaDevices = globalThis.navigator ? globalThis.navigator.mediaDevices : null,
    AudioContextClass = globalThis.AudioContext || globalThis.webkitAudioContext || null,
    windowSize = 2048,
    frameCadenceMs = 50,
    setTimeoutFn = (fn, ms) => globalThis.setTimeout(fn, ms),
    clearTimeoutFn = (id) => globalThis.clearTimeout(id),
    nowFn = () => (globalThis.performance && typeof globalThis.performance.now === 'function' ? globalThis.performance.now() : Date.now()),
    secureContext = typeof globalThis.isSecureContext === 'boolean' ? globalThis.isSecureContext : true,
    onFrame = () => {},
    onStateChange = () => {},
    onError = () => {},
  } = {}) {
    if (!Number.isInteger(windowSize) || windowSize < 64 || windowSize > 32768 || (windowSize & (windowSize - 1)) !== 0) {
      throw new RangeError('invalid_window_size');
    }
    this.mediaDevices = mediaDevices;
    this.AudioContextClass = AudioContextClass;
    this.windowSize = windowSize;
    this.frameCadenceMs = frameCadenceMs;
    this.setTimeoutFn = setTimeoutFn;
    this.clearTimeoutFn = clearTimeoutFn;
    this.nowFn = nowFn;
    this.secureContext = secureContext;
    this.onFrame = onFrame;
    this.onStateChange = onStateChange;
    this.onError = onError;
    this.state = CAPTURE_STATES.IDLE;
    this.reason = null;
    this.errorCode = null;
    this.sessionToken = 0;
    this.targetRevision = null;
    this._active = null;
    this._timerId = null;
  }

  setTargetRevision(token) {
    this.targetRevision = token;
  }

  _transition(state, meta = {}) {
    this.state = state;
    this.reason = meta.reason || null;
    this.errorCode = meta.errorCode || null;
    this.onStateChange({ state, reason: this.reason, errorCode: this.errorCode });
  }

  _teardown(active) {
    if (!active) return;
    if (this._timerId !== null) {
      try {
        this.clearTimeoutFn(this._timerId);
      } catch {
        // ignore
      }
      this._timerId = null;
    }
    for (const track of active.tracks) {
      try {
        track.onended = null;
        track.onmute = null;
        if (track && typeof track.stop === 'function') track.stop();
      } catch {
        // best effort
      }
    }
    try {
      active.source.disconnect();
    } catch {
      // ignore
    }
    try {
      active.analyser.disconnect();
    } catch {
      // ignore
    }
    try {
      const result = active.context.close();
      if (result && typeof result.catch === 'function') result.catch(() => {});
    } catch {
      // ignore
    }
    if (this._active === active) this._active = null;
  }

  async start() {
    if (!this.secureContext) {
      this._transition(CAPTURE_STATES.INSECURE_CONTEXT, { errorCode: 'insecure_context', reason: 'start' });
      return { ok: false, errorCode: 'insecure_context' };
    }
    if (!this.mediaDevices || typeof this.mediaDevices.getUserMedia !== 'function' || typeof this.AudioContextClass !== 'function') {
      this._transition(CAPTURE_STATES.UNAVAILABLE, { errorCode: 'unsupported', reason: 'start' });
      this.onError({ code: 'unsupported', name: null });
      return { ok: false, errorCode: 'unsupported' };
    }
    if (this._active || this.state === CAPTURE_STATES.REQUESTING_PERMISSION) {
      this.stop('restart');
    }
    const token = ++this.sessionToken;
    this._transition(CAPTURE_STATES.REQUESTING_PERMISSION, { reason: 'start' });

    let stream = null;
    let context = null;
    let source = null;
    let analyser = null;
    try {
      stream = await this.mediaDevices.getUserMedia({
        audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
      });
      if (token !== this.sessionToken) {
        stopTracksOf(stream);
        return { ok: false, stale: true };
      }
      if (!stream || typeof stream.getTracks !== 'function') {
        throw Object.assign(new Error('stream_unavailable'), { code: 'unavailable' });
      }
      context = new this.AudioContextClass({ latencyHint: 'interactive' });
      if (context.state === 'suspended' && typeof context.resume === 'function') {
        try {
          await context.resume();
        } catch {
          throw Object.assign(new Error('context_suspended'), { code: 'context_suspended' });
        }
      }
      if (token !== this.sessionToken) {
        if (context && typeof context.close === 'function') {
          try { context.close(); } catch { /* ignore */ }
        }
        stopTracksOf(stream);
        return { ok: false, stale: true };
      }
      if (context.state !== 'running') {
        throw Object.assign(new Error('context_suspended'), { code: 'context_suspended' });
      }
      source = context.createMediaStreamSource(stream);
      analyser = context.createAnalyser();
      analyser.fftSize = this.windowSize;
      if ('smoothingTimeConstant' in analyser) analyser.smoothingTimeConstant = 0;
      // Microphone input is connected ONLY to the analyser. Nothing is routed
      // to context.destination, so captured sound never reaches the speaker.
      source.connect(analyser);
      const samples = new Float32Array(this.windowSize);
      const tracks = stream.getTracks();
      const active = { stream, context, source, analyser, samples, tracks, token };
      this._active = active;
      for (const track of tracks) {
        track.onended = () => this._handleTrackInterrupt(token, 'track_ended');
        track.onmute = () => this._handleTrackInterrupt(token, 'track_muted');
      }
      this._transition(CAPTURE_STATES.LISTENING, { reason: 'started' });
      this._schedule(token);
      return { ok: true, state: CAPTURE_STATES.LISTENING, sessionToken: token, sampleRate: context.sampleRate };
    } catch (error) {
      const code = error && error.code === 'context_suspended' ? 'context_suspended' : (error && error.stale ? 'unavailable' : mapCaptureError(error));
      if (stream) stopTracksOf(stream);
      if (context && typeof context.close === 'function') {
        try {
          const result = context.close();
          if (result && typeof result.catch === 'function') result.catch(() => {});
        } catch { /* ignore */ }
      }
      if (token !== this.sessionToken) {
        return { ok: false, stale: true };
      }
      this._transition(stateForError(code), { errorCode: code, reason: 'start_failed' });
      this.onError({ code, name: error && error.name ? error.name : null });
      return { ok: false, errorCode: code };
    }
  }

  _schedule(token) {
    if (token !== this.sessionToken || !this._active || this.state !== CAPTURE_STATES.LISTENING) return;
    this._timerId = this.setTimeoutFn(() => {
      this._timerId = null;
      this._tick(token);
    }, this.frameCadenceMs);
  }

  _tick(token) {
    if (token !== this.sessionToken || !this._active || this.state !== CAPTURE_STATES.LISTENING) return;
    const active = this._active;
    try {
      active.analyser.getFloatTimeDomainData(active.samples);
      this.onFrame({
        samples: active.samples,
        sampleRate: active.context.sampleRate,
        windowSize: active.samples.length,
        timestampMs: this.nowFn(),
        targetRevision: this.targetRevision,
      });
    } catch (error) {
      this.onError({ code: 'frame_error', name: error && error.name ? error.name : null });
    } finally {
      if (token === this.sessionToken && this._active === active && this.state === CAPTURE_STATES.LISTENING) {
        this._schedule(token);
      }
    }
  }

  _handleTrackInterrupt(token, reason) {
    if (token !== this.sessionToken) return;
    const active = this._active;
    this.sessionToken += 1;
    this._teardown(active);
    this._transition(CAPTURE_STATES.INTERRUPTED, { reason, errorCode: reason });
    this.onError({ code: reason, name: null });
  }

  interrupt(reason = 'interrupted') {
    const active = this._active;
    this.sessionToken += 1;
    this._teardown(active);
    this._transition(CAPTURE_STATES.INTERRUPTED, { reason, errorCode: reason });
    return { ok: true, state: CAPTURE_STATES.INTERRUPTED, reason };
  }

  stop(reason = 'user') {
    const hadWork = Boolean(this._active) || this.state === CAPTURE_STATES.REQUESTING_PERMISSION;
    const active = this._active;
    this.sessionToken += 1;
    this._teardown(active);
    if (hadWork || this.state !== CAPTURE_STATES.IDLE) {
      this._transition(CAPTURE_STATES.IDLE, { reason });
    }
    return { ok: true, state: CAPTURE_STATES.IDLE, reason };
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

  isActive() {
    return Boolean(this._active) && this.state === CAPTURE_STATES.LISTENING;
  }
}
