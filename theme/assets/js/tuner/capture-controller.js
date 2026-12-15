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

function closeContext(context) {
  if (!context || typeof context.close !== 'function') return;
  try {
    const result = context.close();
    if (result && typeof result.catch === 'function') result.catch(() => {});
  } catch {
    // ignore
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

  _detachContextEvents(record) {
    const context = record && record.context;
    const handler = record && record.contextStateHandler;
    if (!context || !handler) return;
    try {
      if (typeof context.removeEventListener === 'function') {
        context.removeEventListener('statechange', handler);
      } else if (context.onstatechange === handler) {
        context.onstatechange = null;
      }
    } catch {
      // ignore
    }
    record.contextStateHandler = null;
  }

  _teardown(record) {
    if (!record) return;
    if (record.tornDown) return;
    record.tornDown = true;
    if (this._timerId !== null) {
      try {
        this.clearTimeoutFn(this._timerId);
      } catch {
        // ignore
      }
      this._timerId = null;
    }
    this._detachContextEvents(record);
    for (const track of record.tracks || []) {
      try {
        track.onended = null;
        track.onmute = null;
        if (track && typeof track.stop === 'function') track.stop();
      } catch {
        // best effort
      }
    }
    if (record.source) {
      try {
        record.source.disconnect();
      } catch {
        // ignore
      }
    }
    if (record.analyser) {
      try {
        record.analyser.disconnect();
      } catch {
        // ignore
      }
    }
    if (!record.contextClosed) {
      record.contextClosed = true;
      closeContext(record.context);
    }
    if (this._active === record) this._active = null;
  }

  _attachContextEvents(record) {
    const context = record.context;
    if (!context) return;
    const handler = () => this._handleContextState(record.token, record);
    record.contextStateHandler = handler;
    try {
      if (typeof context.addEventListener === 'function') {
        context.addEventListener('statechange', handler);
      } else {
        context.onstatechange = handler;
      }
    } catch {
      // Context events are best-effort on older engines.
    }
  }

  _handleContextState(token, record) {
    if (token !== this.sessionToken || this._active !== record) return;
    const context = record.context;
    if (!context) return;
    if (context.state === 'running') return;
    if (context.state === 'suspended' || context.state === 'interrupted') {
      this.sessionToken += 1;
      this._teardown(record);
      this._transition(CAPTURE_STATES.SUSPENDED, {
        reason: `context_${context.state}`,
        errorCode: 'context_suspended',
      });
      this.onError({ code: 'context_suspended', name: context.state });
      return;
    }
    if (context.state === 'closed') {
      this.sessionToken += 1;
      this._teardown(record);
      this._transition(CAPTURE_STATES.INTERRUPTED, {
        reason: 'context_closed',
        errorCode: 'context_closed',
      });
      this.onError({ code: 'context_closed', name: null });
    }
  }

  _attachTrackEvents(record) {
    for (const track of record.tracks) {
      try {
        track.onended = () => this._handleTrackInterrupt(record.token, 'track_ended');
        track.onmute = () => this._handleTrackInterrupt(record.token, 'track_muted');
      } catch {
        // Best effort for synthetic or partially implemented tracks.
      }
    }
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

    let record = null;
    try {
      const stream = await this.mediaDevices.getUserMedia({
        audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
      });
      if (token !== this.sessionToken) {
        stopTracksOf(stream);
        return { ok: false, stale: true };
      }
      if (!stream || typeof stream.getTracks !== 'function') {
        throw Object.assign(new Error('stream_unavailable'), { code: 'unavailable' });
      }
      const tracks = stream.getTracks();
      // Ownership is registered immediately after permission resolves, before
      // any AudioContext creation or await, so stop/background can tear down
      // provisional tracks and context synchronously at any point.
      record = {
        stream,
        context: null,
        source: null,
        analyser: null,
        samples: null,
        tracks,
        token,
        tornDown: false,
        contextClosed: false,
        contextStateHandler: null,
      };
      this._active = record;
      this._attachTrackEvents(record);

      const context = new this.AudioContextClass({ latencyHint: 'interactive' });
      record.context = context;
      this._attachContextEvents(record);
      if (context.state === 'suspended' && typeof context.resume === 'function') {
        try {
          await context.resume();
        } catch {
          if (token !== this.sessionToken) return { ok: false, stale: true };
          throw Object.assign(new Error('context_suspended'), { code: 'context_suspended' });
        }
      }
      if (token !== this.sessionToken || this._active !== record || record.tornDown) {
        if (this._active === record) this._teardown(record);
        return { ok: false, stale: true };
      }
      if (context.state !== 'running') {
        throw Object.assign(new Error('context_suspended'), { code: 'context_suspended' });
      }
      const source = context.createMediaStreamSource(stream);
      record.source = source;
      const analyser = context.createAnalyser();
      record.analyser = analyser;
      analyser.fftSize = this.windowSize;
      if ('smoothingTimeConstant' in analyser) analyser.smoothingTimeConstant = 0;
      // Microphone input is connected ONLY to the analyser. Nothing is routed
      // to context.destination, so captured sound never reaches the speaker.
      source.connect(analyser);
      record.samples = new Float32Array(this.windowSize);
      this._transition(CAPTURE_STATES.LISTENING, { reason: 'started' });
      this._schedule(token);
      return { ok: true, state: CAPTURE_STATES.LISTENING, sessionToken: token, sampleRate: context.sampleRate };
    } catch (error) {
      if (record) {
        if (this._active === record) {
          this._teardown(record);
        } else if (!record.tornDown) {
          // A stale record can remain if ownership was transferred; clean it.
          this._teardown(record);
        }
      }
      if (token !== this.sessionToken) {
        return { ok: false, stale: true };
      }
      const code = error && error.code === 'context_suspended' ? 'context_suspended' : mapCaptureError(error);
      this._transition(stateForError(code), { errorCode: code, reason: 'start_failed' });
      this.onError({ code, name: error && error.name ? error.name : null });
      return { ok: false, errorCode: code };
    }
  }

  _schedule(token) {
    if (token !== this.sessionToken || !this._active || this.state !== CAPTURE_STATES.LISTENING) return;
    if (this._active.token !== token) return;
    this._timerId = this.setTimeoutFn(() => {
      this._timerId = null;
      this._tick(token);
    }, this.frameCadenceMs);
  }

  _tick(token) {
    if (token !== this.sessionToken || !this._active || this._active.token !== token || this.state !== CAPTURE_STATES.LISTENING) return;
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
    const hadWork = Boolean(active) || this.state === CAPTURE_STATES.REQUESTING_PERMISSION;
    this.sessionToken += 1;
    this._teardown(active);
    if (hadWork || this.state !== CAPTURE_STATES.IDLE) {
      this._transition(CAPTURE_STATES.INTERRUPTED, { reason, errorCode: reason });
    }
    return { ok: true, state: this.state, reason };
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
    return Boolean(this._active) && this._active.phase !== 'closed' && this.state === CAPTURE_STATES.LISTENING;
  }
}
