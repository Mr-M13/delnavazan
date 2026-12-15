import test from 'node:test';
import assert from 'node:assert/strict';
import { ReferenceTonePlayer, ReferenceToneError } from '../../../theme/assets/js/tuner/reference-tone.js';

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

function makeAudioEnv({ startState = 'running', resumeFails = false, staySuspended = false, deferResume = false } = {}) {
  const instances = [];
  class FakeParam {
    constructor() { this.events = []; }
    setValueAtTime(value, time) { this.events.push(['set', value, time]); }
    linearRampToValueAtTime(value, time) { this.events.push(['linear', value, time]); }
  }
  class FakeOscillator {
    constructor() {
      this.type = 'sine';
      this.frequency = new FakeParam();
      this.connections = [];
      this.disconnected = false;
      this.startedAt = null;
      this.stoppedAt = null;
      this.stopCalls = 0;
      this.onended = null;
    }
    connect(node) { this.connections.push(node); }
    disconnect() { this.disconnected = true; }
    start(time) { this.startedAt = time; }
    stop(time) {
      this.stopCalls += 1;
      if (time !== undefined) this.stoppedAt = time;
      if (this.autoEnd) {
        this.autoEnd = false;
        if (typeof this.onended === 'function') this.onended();
      }
    }
  }
  class FakeGain {
    constructor() {
      this.gain = new FakeParam();
      this.connections = [];
      this.disconnected = false;
    }
    connect(node) { this.connections.push(node); }
    disconnect() { this.disconnected = true; }
  }
  class FakeContext {
    constructor(options) {
      this.options = options;
      this.state = startState;
      this.currentTime = 5;
      this.destination = { name: 'destination' };
      this.closed = false;
      this.oscillators = [];
      this.gains = [];
      this.resumeResolvers = [];
      instances.push(this);
    }
    createOscillator() {
      const oscillator = new FakeOscillator();
      this.oscillators.push(oscillator);
      return oscillator;
    }
    createGain() {
      const gain = new FakeGain();
      this.gains.push(gain);
      return gain;
    }
    async resume() {
      if (deferResume) {
        await new Promise((resolve, reject) => this.resumeResolvers.push({ resolve, reject }));
      }
      if (resumeFails) throw Object.assign(new Error('blocked'), { name: 'NotAllowedError' });
      if (!staySuspended && !this.closed) this.state = 'running';
    }
    async close() { this.closed = true; this.state = 'closed'; }
  }
  return { FakeContext, instances };
}

test('invalid frequency rejects before creating audio context', async () => {
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  for (const frequency of [0, -5, NaN, Infinity, 19, 20001, '440']) {
    await assert.rejects(player.play(frequency), (error) => error instanceof ReferenceToneError && error.code === 'invalid_frequency');
  }
  assert.equal(env.instances.length, 0);
});

test('plays a quiet sine oscillator with envelope and only its own gain to destination', async () => {
  const env = makeAudioEnv();
  const states = [];
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext, onStateChange: (e) => states.push(e.state), durationMs: 500, attackMs: 20, releaseMs: 80 });
  const promise = player.play(440);
  const ctx = env.instances[0];
  assert.equal(ctx.oscillators.length, 1);
  const oscillator = ctx.oscillators[0];
  const gain = ctx.gains[0];
  assert.equal(oscillator.type, 'sine');
  assert.deepEqual(oscillator.frequency.events, [['set', 440, 5]]);
  assert.deepEqual(gain.gain.events, [
    ['set', 0, 5],
    ['linear', 0.12, 5.02],
    ['set', 0.12, 5.52],
    ['linear', 0, 5.6],
  ]);
  assert.deepEqual(oscillator.connections, [gain]);
  assert.deepEqual(gain.connections, [ctx.destination]);
  assert.equal(oscillator.startedAt, 5);
  assert.ok(Math.abs(oscillator.stoppedAt - 5.62) < 1e-9);
  assert.equal(player.isPlaying(), true);
  assert.equal(player.state, 'playing');
  oscillator.onended();
  const result = await promise;
  assert.deepEqual(result, { stopped: false, finished: true });
  assert.equal(player.isPlaying(), false);
  assert.equal(player.state, 'idle');
  assert.equal(oscillator.disconnected, true);
  assert.equal(gain.disconnected, true);
  assert.deepEqual(states, ['playing', 'idle']);
});

test('new playback stops previous tone cleanly and resolves old promise', async () => {
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  const first = player.play(440);
  const firstOsc = env.instances[0].oscillators[0];
  const second = player.play(550);
  const ctx = env.instances[0];
  const secondOsc = ctx.oscillators[1];
  assert.equal(firstOsc.disconnected, true);
  assert.equal(firstOsc.stopCalls >= 1, true);
  assert.equal(player.isPlaying(), true);
  // Late onended from the replaced oscillator cannot finish the new tone.
  firstOsc.onended = null;
  const firstResult = await first;
  assert.equal(firstResult.stopped, true);
  assert.equal(firstResult.finished, false);
  assert.equal(player.isPlaying(), true);
  assert.equal(secondOsc.disconnected, false);
  secondOsc.onended();
  const secondResult = await second;
  assert.equal(secondResult.finished, true);
  assert.equal(player.isPlaying(), false);
});

test('rapid repeated playback leaves only the newest frequency active', async () => {
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  const promises = [];
  for (const frequency of [220, 330, 440, 550]) {
    promises.push(player.play(frequency));
  }
  const ctx = env.instances[0];
  assert.equal(ctx.oscillators.length, 4);
  assert.deepEqual(ctx.oscillators.slice(0, 3).map((o) => o.disconnected), [true, true, true]);
  assert.equal(ctx.oscillators[3].disconnected, false);
  const results = await Promise.all(promises.slice(0, 3));
  assert.ok(results.every((r) => r.stopped === true && r.finished === false));
  ctx.oscillators[3].onended();
  assert.deepEqual(await promises[3], { stopped: false, finished: true });
  // Only the newest oscillator reaches the destination.
  assert.equal(ctx.gains.slice(0, 3).every((g) => g.disconnected), true);
  assert.equal(ctx.gains[3].disconnected, true);
  assert.equal(ctx.gains[3].connections[0], ctx.destination);
});

test('stop silences active tone and is idempotent', async () => {
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  const promise = player.play(440);
  const oscillator = env.instances[0].oscillators[0];
  const result = player.stop('user');
  assert.equal(result.ok, true);
  assert.equal(player.isPlaying(), false);
  assert.equal(player.state, 'idle');
  assert.equal(oscillator.disconnected, true);
  assert.deepEqual(await promise, { stopped: true, finished: false, reason: 'user' });
  const second = player.stop('again');
  assert.equal(second.state, 'idle');
  await player.dispose();
  await player.dispose();
  assert.equal(env.instances[0].closed, true);
});

test('suspended context resumes; resume failure and still-suspended fail cleanly', async () => {
  const okEnv = makeAudioEnv({ startState: 'suspended' });
  const okPlayer = new ReferenceTonePlayer({ AudioContextClass: okEnv.FakeContext });
  const okPromise = okPlayer.play(440);
  await Promise.resolve();
  okEnv.instances[0].oscillators[0].onended();
  assert.equal((await okPromise).finished, true);

  const failing = new ReferenceTonePlayer({
    AudioContextClass: makeAudioEnv({ startState: 'suspended', resumeFails: true }).FakeContext,
  });
  await assert.rejects(failing.play(440), (error) => error.code === 'resume_not_allowed');
  assert.equal(failing.isPlaying(), false);

  const stuck = new ReferenceTonePlayer({
    AudioContextClass: makeAudioEnv({ startState: 'suspended', staySuspended: true }).FakeContext,
  });
  await assert.rejects(stuck.play(440), (error) => error.code === 'context_suspended');
  assert.equal(stuck.isPlaying(), false);
});

test('stop during pending resume prevents stale playback', async () => {
  const env = makeAudioEnv({ startState: 'suspended' });
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  const promise = player.play(440);
  player.stop('background');
  await promise;
  assert.equal(player.isPlaying(), false);
  assert.equal(env.instances[0].oscillators.length, 0);
});

test('reference tone works without microphone and stops on background/pagehide', async () => {
  const winTarget = (() => {
    const listeners = new Map();
    return {
      addEventListener(type, fn) { if (!listeners.has(type)) listeners.set(type, new Set()); listeners.get(type).add(fn); },
      removeEventListener(type, fn) { if (listeners.has(type)) listeners.get(type).delete(fn); },
      dispatch(type) { for (const fn of [...(listeners.get(type) || [])]) fn(); },
      listeners,
    };
  })();
  const doc = { visibilityState: 'visible', hidden: false, addEventListener() {}, removeEventListener() {} };
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  const detach = player.attachLifecycle(winTarget, doc);
  const promise = player.play(440);
  winTarget.dispatch('pagehide');
  assert.equal(player.isPlaying(), false);
  assert.equal(env.instances[0].oscillators[0].disconnected, true);
  assert.equal((await promise).stopped, true);
  detach();
  assert.equal((winTarget.listeners.get('pagehide') || new Set()).size, 0);
});

test('missing AudioContext reports unsupported', async () => {
  const player = new ReferenceTonePlayer({ AudioContextClass: null });
  await assert.rejects(player.play(440), (error) => error.code === 'unsupported');
});

test('backgrounding closes the reference AudioContext and the next gesture opens a fresh one', async () => {
  const win = makeTarget();
  const doc = { visibilityState: 'visible', hidden: false, addEventListener() {}, removeEventListener() {} };
  const env = makeAudioEnv();
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  player.attachLifecycle(win, doc);
  const firstPromise = player.play(440);
  const firstCtx = env.instances[0];
  assert.equal(firstCtx.closed, false);
  win.dispatch('pagehide');
  assert.equal(firstCtx.closed, true);
  assert.equal((await firstPromise).stopped, true);
  assert.equal(player.isPlaying(), false);
  // Next playback after background creates a new context lazily.
  const secondPromise = player.play(550);
  assert.equal(env.instances.length, 2);
  const secondCtx = env.instances[1];
  assert.notEqual(secondCtx, firstCtx);
  assert.equal(secondCtx.closed, false);
  assert.equal(secondCtx.oscillators.length, 1);
  secondCtx.oscillators[0].onended();
  assert.equal((await secondPromise).finished, true);
  await player.dispose();
});

test('pagehide during a pending resume closes the context and prevents stale playback', async () => {
  const env = makeAudioEnv({ startState: 'suspended', deferResume: true });
  const win = makeTarget();
  const doc = { visibilityState: 'visible', hidden: false, addEventListener() {}, removeEventListener() {} };
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext });
  player.attachLifecycle(win, doc);
  const promise = player.play(440);
  await new Promise((resolve) => setImmediate(resolve));
  const ctx = env.instances[0];
  assert.equal(ctx.resumeResolvers.length, 1);
  assert.equal(ctx.closed, false);
  win.dispatch('pagehide');
  assert.equal(ctx.closed, true);
  assert.equal(player.isPlaying(), false);
  ctx.resumeResolvers[0].resolve();
  const result = await promise;
  assert.equal(result.stopped, true);
  assert.equal(ctx.oscillators.length, 0);
  assert.equal(player.state, 'idle');
});

test('suspended context statechange closes the context and next play recovers', async () => {
  const env = makeAudioEnv();
  const errors = [];
  const player = new ReferenceTonePlayer({ AudioContextClass: env.FakeContext, onError: (event) => errors.push(event) });
  const promise = player.play(440);
  const ctx = env.instances[0];
  assert.equal(typeof ctx.onstatechange, 'function');
  const staleHandler = ctx.onstatechange;
  ctx.state = 'suspended';
  staleHandler();
  assert.equal(ctx.closed, true);
  assert.equal(player.isPlaying(), false);
  assert.equal(errors.at(-1).code, 'context_suspended');
  const stopped = await promise;
  assert.equal(stopped.stopped, true);
  // Stale handler cannot affect a newer context.
  const secondPromise = player.play(550);
  const secondCtx = env.instances[1];
  staleHandler();
  assert.equal(secondCtx.closed, false);
  assert.equal(player.isPlaying(), true);
  secondCtx.oscillators[0].onended();
  assert.equal((await secondPromise).finished, true);
});
