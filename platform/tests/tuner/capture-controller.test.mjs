import test from 'node:test';
import assert from 'node:assert/strict';
import { CaptureController, CAPTURE_STATES } from '../../../theme/assets/js/tuner/capture-controller.js';

function makeStream(count = 1) {
  const tracks = Array.from({ length: count }, () => ({
    stopped: 0,
    onended: null,
    onmute: null,
    stop() { this.stopped += 1; },
  }));
  return { tracks, getTracks() { return tracks; } };
}

function makeAudioEnv({ resumeFails = false, staySuspended = false, startState = null } = {}) {
  const instances = [];
  class FakeSource {
    constructor(stream) {
      this.stream = stream;
      this.connections = [];
      this.disconnected = false;
    }
    connect(node) { this.connections.push(node); }
    disconnect() { this.disconnected = true; }
  }
  class FakeAnalyser {
    constructor() {
      this.fftSize = 2048;
      this.smoothingTimeConstant = 1;
      this.connections = [];
      this.disconnected = false;
    }
    connect(node) { this.connections.push(node); }
    disconnect() { this.disconnected = true; }
    getFloatTimeDomainData(buffer) {
      buffer[0] = 0.25;
      buffer[buffer.length - 1] = -0.25;
    }
  }
  class FakeContext {
    constructor(options) {
      this.options = options;
      this.state = startState || (staySuspended ? 'suspended' : 'running');
      this.sampleRate = 48000;
      this.currentTime = 0;
      this.destination = { name: 'destination' };
      this.closed = false;
      this.sources = [];
      this.analysers = [];
      instances.push(this);
    }
    createMediaStreamSource(stream) {
      const source = new FakeSource(stream);
      this.sources.push(source);
      return source;
    }
    createAnalyser() {
      const analyser = new FakeAnalyser();
      this.analysers.push(analyser);
      return analyser;
    }
    async resume() {
      if (resumeFails) throw Object.assign(new Error('resume failed'), { name: 'NotAllowedError' });
      if (!staySuspended) this.state = 'running';
    }
    async close() {
      this.closed = true;
      this.state = 'closed';
    }
  }
  return { FakeContext, instances };
}

function makeScheduler() {
  let nextId = 1;
  const timers = new Map();
  return {
    timers,
    setTimeoutFn: (fn) => {
      const id = nextId++;
      timers.set(id, fn);
      return id;
    },
    clearTimeoutFn: (id) => { timers.delete(id); },
    runNext() {
      const entry = [...timers.entries()][0];
      if (!entry) return false;
      timers.delete(entry[0]);
      entry[1]();
      return true;
    },
  };
}

function makeTarget() {
  const listeners = new Map();
  return {
    listeners,
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, new Set());
      listeners.get(type).add(fn);
    },
    removeEventListener(type, fn) {
      if (listeners.has(type)) listeners.get(type).delete(fn);
    },
    dispatch(type) {
      for (const fn of [...(listeners.get(type) || [])]) fn();
    },
  };
}

function setup(overrides = {}) {
  const stream = makeStream();
  const env = makeAudioEnv();
  const scheduler = makeScheduler();
  const events = [];
  const frames = [];
  const errors = [];
  let now = 100;
  const mediaDevices = {
    calls: [],
    getUserMedia: async (constraints) => {
      mediaDevices.calls.push(constraints);
      return stream;
    },
  };
  const controller = new CaptureController({
    mediaDevices,
    AudioContextClass: env.FakeContext,
    setTimeoutFn: scheduler.setTimeoutFn,
    clearTimeoutFn: scheduler.clearTimeoutFn,
    nowFn: () => now,
    onFrame: (frame) => frames.push(frame),
    onStateChange: (event) => events.push(event),
    onError: (event) => errors.push(event),
    ...overrides,
  });
  return {
    controller, stream, env, scheduler, events, frames, errors, mediaDevices,
    setNow: (value) => { now = value; },
  };
}

test('successful start listens, requests unprocessed audio, routes only to analyser and tags frames', async () => {
  const { controller, stream, env, scheduler, frames, events, mediaDevices, setNow } = setup();
  const result = await controller.start();
  assert.equal(result.ok, true);
  assert.equal(result.sampleRate, 48000);
  assert.equal(controller.state, CAPTURE_STATES.LISTENING);
  assert.deepEqual(mediaDevices.calls, [{ audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false } }]);
  const ctx = env.instances[0];
  assert.equal(ctx.sources.length, 1);
  assert.equal(ctx.analysers.length, 1);
  assert.equal(ctx.analysers[0].fftSize, 2048);
  // Microphone input reaches ONLY the analyser; nothing is connected to destination.
  assert.deepEqual(ctx.sources[0].connections, [ctx.analysers[0]]);
  assert.equal(ctx.analysers[0].connections.length, 0);
  assert.equal(ctx.sources[0].connections.includes(ctx.destination), false);

  controller.setTargetRevision(7);
  setNow(250);
  assert.equal(scheduler.runNext(), true);
  assert.equal(frames.length, 1);
  assert.equal(frames[0].samples.length, 2048);
  assert.equal(frames[0].sampleRate, 48000);
  assert.equal(frames[0].timestampMs, 250);
  assert.equal(frames[0].targetRevision, 7);
  assert.equal(frames[0].samples[0], 0.25);
  // Reusable buffer identity across frames.
  const firstBuffer = frames[0].samples;
  controller.setTargetRevision(8);
  setNow(300);
  assert.equal(scheduler.runNext(), true);
  assert.equal(frames.length, 2);
  assert.equal(frames[1].samples, firstBuffer);
  assert.equal(frames[1].targetRevision, 8);
  assert.ok(events.some((e) => e.state === CAPTURE_STATES.REQUESTING_PERMISSION));
  assert.ok(events.some((e) => e.state === CAPTURE_STATES.LISTENING));

  const stop = controller.stop('user');
  assert.equal(stop.ok, true);
  assert.equal(controller.state, CAPTURE_STATES.IDLE);
  assert.equal(stream.tracks[0].stopped, 1);
  assert.equal(ctx.sources[0].disconnected, true);
  assert.equal(ctx.analysers[0].disconnected, true);
  assert.equal(ctx.analysers[0].disconnected, true);
  assert.equal(ctx.closed, true);
  assert.equal(scheduler.timers.size, 0);
  // Idempotent second stop and no late frames.
  controller.stop('again');
  assert.equal(stream.tracks[0].stopped, 1);
  assert.equal(scheduler.runNext(), false);
  assert.equal(frames.length, 2);
});

test('permission and device failures map to distinct states', async () => {
  const cases = [
    ['NotAllowedError', CAPTURE_STATES.DENIED, 'permission_denied'],
    ['NotFoundError', CAPTURE_STATES.NO_DEVICE, 'no_device'],
    ['NotReadableError', CAPTURE_STATES.DEVICE_BUSY, 'device_busy'],
    ['WeirdError', CAPTURE_STATES.UNAVAILABLE, 'unavailable'],
  ];
  for (const [name, expectedState, expectedCode] of cases) {
    const env = makeAudioEnv();
    const errors = [];
    const controller = new CaptureController({
      mediaDevices: { getUserMedia: async () => { throw Object.assign(new Error(name), { name }); } },
      AudioContextClass: env.FakeContext,
      onError: (event) => errors.push(event),
    });
    const result = await controller.start();
    assert.equal(result.ok, false);
    assert.equal(result.errorCode, expectedCode);
    assert.equal(controller.state, expectedState);
    assert.equal(errors[0].code, expectedCode);
    assert.equal(env.instances.length, 0);
  }
});

test('unsupported audio or insecure context fails closed before requesting permission', async () => {
  let gumCalled = false;
  const insecure = new CaptureController({
    secureContext: false,
    mediaDevices: { getUserMedia: async () => { gumCalled = true; return makeStream(); } },
    AudioContextClass: makeAudioEnv().FakeContext,
  });
  const insecureResult = await insecure.start();
  assert.equal(insecureResult.ok, false);
  assert.equal(insecureResult.errorCode, 'insecure_context');
  assert.equal(insecure.state, CAPTURE_STATES.INSECURE_CONTEXT);

  let gumCalled2 = false;
  const unsupported = new CaptureController({
    mediaDevices: null,
    AudioContextClass: null,
  });
  const unsupportedResult = await unsupported.start();
  assert.equal(unsupportedResult.ok, false);
  assert.equal(unsupportedResult.errorCode, 'unsupported');
  assert.equal(unsupported.state, CAPTURE_STATES.UNAVAILABLE);
  assert.equal(gumCalled, false);
  assert.equal(gumCalled2, false);
});

test('suspended AudioContext cleans up and reports context_suspended', async () => {
  for (const options of [{ staySuspended: true }, { startState: 'suspended', resumeFails: true }]) {
    const stream = makeStream(2);
    const env = makeAudioEnv(options);
    const controller = new CaptureController({
      mediaDevices: { getUserMedia: async () => stream },
      AudioContextClass: env.FakeContext,
    });
    const result = await controller.start();
    assert.equal(result.ok, false);
    assert.equal(result.errorCode, 'context_suspended');
    assert.equal(controller.state, CAPTURE_STATES.SUSPENDED);
    assert.equal(stream.tracks[0].stopped, 1);
    assert.equal(stream.tracks[1].stopped, 1);
    assert.equal(env.instances[0].closed, true);
  }
});

test('late permission result after stop is stopped immediately and never creates audio', async () => {
  let resolveGum;
  const env = makeAudioEnv();
  const controller = new CaptureController({
    mediaDevices: { getUserMedia: () => new Promise((resolve) => { resolveGum = resolve; }) },
    AudioContextClass: env.FakeContext,
  });
  const promise = controller.start();
  assert.equal(controller.state, CAPTURE_STATES.REQUESTING_PERMISSION);
  controller.stop('pagehide');
  const stream = makeStream(2);
  resolveGum(stream);
  const result = await promise;
  assert.equal(result.ok, false);
  assert.equal(result.stale, true);
  assert.equal(stream.tracks[0].stopped, 1);
  assert.equal(stream.tracks[1].stopped, 1);
  assert.equal(env.instances.length, 0);
  assert.equal(controller.state, CAPTURE_STATES.IDLE);
});

test('rapid restart stops the older pending stream and keeps only the current session', async () => {
  const resolvers = [];
  const env = makeAudioEnv();
  const scheduler = makeScheduler();
  const controller = new CaptureController({
    mediaDevices: { getUserMedia: () => new Promise((resolve) => resolvers.push(resolve)) },
    AudioContextClass: env.FakeContext,
    setTimeoutFn: scheduler.setTimeoutFn,
    clearTimeoutFn: scheduler.clearTimeoutFn,
  });
  const first = controller.start();
  const second = controller.start();
  const firstStream = makeStream();
  const secondStream = makeStream();
  resolvers[1](secondStream);
  const secondResult = await second;
  assert.equal(secondResult.ok, true);
  resolvers[0](firstStream);
  const firstResult = await first;
  assert.equal(firstResult.stale, true);
  assert.equal(firstStream.tracks[0].stopped, 1);
  assert.equal(secondStream.tracks[0].stopped, 0);
  assert.equal(env.instances.length, 1);
  assert.equal(controller.state, CAPTURE_STATES.LISTENING);
  controller.stop();
});

test('track ended or muted interrupts, tears down and stops scheduling', async () => {
  for (const eventType of ['onended', 'onmute']) {
    const { controller, stream, env, scheduler, frames, errors, setNow } = setup();
    await controller.start();
    assert.equal(scheduler.runNext(), true);
    assert.equal(frames.length, 1);
    stream.tracks[0][eventType]();
    assert.equal(controller.state, CAPTURE_STATES.INTERRUPTED);
    assert.equal(controller.errorCode, eventType === 'onended' ? 'track_ended' : 'track_muted');
    assert.equal(stream.tracks[0].stopped, 1);
    assert.equal(env.instances[0].closed, true);
    assert.equal(scheduler.timers.size, 0);
    assert.equal(errors.at(-1).code, controller.errorCode);
    setNow(200);
    assert.equal(scheduler.runNext(), false);
    assert.equal(frames.length, 1);
  }
});

test('interrupt cleans up and sets interrupted state', async () => {
  const { controller, stream, env } = setup();
  await controller.start();
  const result = controller.interrupt('route_exit');
  assert.equal(result.state, CAPTURE_STATES.INTERRUPTED);
  assert.equal(controller.state, CAPTURE_STATES.INTERRUPTED);
  assert.equal(controller.reason, 'route_exit');
  assert.equal(stream.tracks[0].stopped, 1);
  assert.equal(env.instances[0].closed, true);
});

test('lifecycle backgrounding and pagehide stop capture and detach removes listeners', async () => {
  const win = makeTarget();
  const doc = makeTarget();
  doc.visibilityState = 'visible';
  doc.hidden = false;
  const { controller, stream, env, scheduler } = setup();
  await controller.start();
  const detach = controller.attachLifecycle(win, doc);
  // Visible change alone does nothing.
  doc.dispatch('visibilitychange');
  assert.equal(controller.state, CAPTURE_STATES.LISTENING);
  // Hidden document (app background/tab hide) stops capture.
  doc.visibilityState = 'hidden';
  doc.hidden = true;
  doc.dispatch('visibilitychange');
  assert.equal(controller.state, CAPTURE_STATES.IDLE);
  assert.equal(controller.reason, 'background');
  assert.equal(stream.tracks[0].stopped, 1);
  assert.equal(env.instances[0].closed, true);
  assert.equal(scheduler.timers.size, 0);

  // Restart, then pagehide stops capture.
  const second = setup();
  const detachSecond = second.controller.attachLifecycle(win, doc);
  await second.controller.start();
  win.dispatch('pagehide');
  assert.equal(second.controller.state, CAPTURE_STATES.IDLE);
  assert.equal(second.controller.reason, 'pagehide');
  assert.equal(second.stream.tracks[0].stopped, 1);
  detach();
  detachSecond();
  assert.equal((win.listeners.get('pagehide') || new Set()).size, 0);
});

test('frame callback errors are reported without breaking the scheduler', async () => {
  const errors = [];
  const { controller, scheduler } = setup({
    onFrame: () => { throw new Error('boom'); },
    onError: (event) => errors.push(event),
  });
  await controller.start();
  assert.equal(scheduler.runNext(), true);
  assert.equal(errors.at(-1).code, 'frame_error');
  assert.equal(controller.state, CAPTURE_STATES.LISTENING);
  assert.equal(scheduler.runNext(), true);
  assert.equal(errors.filter((event) => event.code === 'frame_error').length, 2);
  controller.stop();
});
