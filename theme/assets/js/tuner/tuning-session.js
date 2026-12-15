/**
 * Pure tuning-session state machine for the DelKook tuner.
 *
 * Keeps transient listening state separate from per-unit progress, enforces a
 * consecutive evidence window, drops stale target-revision frames, suppresses
 * evidence during reference-tone playback and settling, and never carries
 * evidence across strings or preset revisions.
 */

import { deltaCents, validatePresetRevision } from './tuning-math.js';

export const LISTENING_STATES = Object.freeze({
  IDLE: 'idle',
  LISTENING: 'listening',
  UNRELIABLE: 'unreliable',
  BELOW: 'below',
  ABOVE: 'above',
  IN_TOLERANCE: 'in_tolerance',
  PAUSED: 'paused',
});

export const UNIT_STATUS = Object.freeze({
  NOT_STARTED: 'not_started',
  TUNED: 'tuned',
  RECHECK: 'recheck',
});

export const DEFAULT_SESSION_CONFIG = Object.freeze({
  toleranceCents: 5,
  minClarity: 0.75,
  requiredStableMs: 500,
  maxAbsDeltaCents: 1200,
  settlingMs: 300,
  minStableFramesForDirection: 2,
  maxFrameGapMs: 250,
  maxEvidenceGapMs: 750,
  stabilityCents: 20,
  octaveGuardCents: 100,
  quietResetMs: 150,
});

function requireCondition(condition, code) {
  if (!condition) {
    const error = new Error(code);
    error.code = code;
    throw error;
  }
}

export class TuningSession {
  constructor({ revision, config = {}, nowMs = 0 } = {}) {
    this.config = { ...DEFAULT_SESSION_CONFIG, ...config };
    requireCondition(Number.isFinite(this.config.toleranceCents) && this.config.toleranceCents > 0, 'invalid_tolerance');
    requireCondition(Number.isFinite(this.config.requiredStableMs) && this.config.requiredStableMs > 0, 'invalid_required_stable_ms');
    requireCondition(Number.isFinite(this.config.settlingMs) && this.config.settlingMs >= 0, 'invalid_settling_ms');
    requireCondition(Number.isInteger(this.config.minStableFramesForDirection) && this.config.minStableFramesForDirection >= 1, 'invalid_min_stable_frames');
    requireCondition(Number.isFinite(this.config.quietResetMs) && this.config.quietResetMs >= 0, 'invalid_quiet_reset_ms');
    this._nowMs = Number.isFinite(nowMs) ? nowMs : 0;
    this._loadRevision(revision);
    this.state = LISTENING_STATES.IDLE;
    this._pending = null;
    this._playbackActive = false;
    this._settleUntilMs = 0;
    this._targetRevisionToken = 1;
    this._lastFrame = null;
    this._validRun = null;
    this._requiresQuietReset = false;
    this._quietSinceMs = null;
  }

  _loadRevision(revision) {
    const resolved = validatePresetRevision(revision);
    this.revision = revision;
    this.revisionId = revision.revision_id;
    this._resolvedTargets = resolved;
    this._units = revision.units.map((unit) => ({
      unitId: unit.unit_id,
      pegId: unit.peg_id,
      displayLabel: unit.display_label,
      toleranceCents: unit.tolerance_cents,
      targetHz: resolved[unit.unit_id],
      status: UNIT_STATUS.NOT_STARTED,
    }));
    this._unitById = new Map(this._units.map((unit) => [unit.unitId, unit]));
    this.selectedUnitId = this._units.length > 0 ? this._units[0].unitId : null;
  }

  get targetRevisionToken() {
    return this._targetRevisionToken;
  }

  startListening(nowMs = this._nowMs) {
    this._nowMs = Number.isFinite(nowMs) ? Math.max(this._nowMs, nowMs) : this._nowMs;
    this._pending = null;
    this._validRun = null;
    this._requiresQuietReset = false;
    this._quietSinceMs = null;
    if (!this._isSuppressed(this._nowMs)) {
      this.state = LISTENING_STATES.LISTENING;
    } else if (this._playbackActive) {
      this.state = LISTENING_STATES.PAUSED;
    }
    return this.snapshot();
  }

  stopListening() {
    this._pending = null;
    this._validRun = null;
    this._requiresQuietReset = false;
    this._quietSinceMs = null;
    this.state = LISTENING_STATES.IDLE;
    return this.snapshot();
  }

  interrupt() {
    this._pending = null;
    this._validRun = null;
    this._quietSinceMs = null;
    this.state = LISTENING_STATES.PAUSED;
    return this.snapshot();
  }

  selectUnit(unitId, nowMs = this._nowMs) {
    requireCondition(this._unitById.has(unitId), 'unknown_unit');
    this._nowMs = Number.isFinite(nowMs) ? Math.max(this._nowMs, nowMs) : this._nowMs;
    if (this.selectedUnitId !== unitId) {
      this.selectedUnitId = unitId;
      this._targetRevisionToken += 1;
      this._pending = null;
      this._validRun = null;
      this._requiresQuietReset = false;
      this._quietSinceMs = null;
      if (this.state !== LISTENING_STATES.IDLE && this.state !== LISTENING_STATES.PAUSED && !this._isSuppressed(this._nowMs)) {
        this.state = LISTENING_STATES.LISTENING;
      }
    }
    return this.snapshot();
  }

  setPlaybackActive(active, nowMs = this._nowMs) {
    this._nowMs = Number.isFinite(nowMs) ? Math.max(this._nowMs, nowMs) : this._nowMs;
    this._pending = null;
    this._validRun = null;
    if (active) {
      this._playbackActive = true;
      this.state = LISTENING_STATES.PAUSED;
    } else if (this._playbackActive) {
      this._playbackActive = false;
      this._settleUntilMs = this._nowMs + this.config.settlingMs;
      if (this.state === LISTENING_STATES.PAUSED) this.state = LISTENING_STATES.LISTENING;
    }
    return this.snapshot();
  }

  _isSuppressed(nowMs) {
    return this._playbackActive || nowMs < this._settleUntilMs;
  }

  handleFrame(frame) {
    const {
      detectedHz = null,
      clarity = 0,
      timestampMs = this._nowMs,
      targetRevision = this._targetRevisionToken,
      signal = null,
    } = frame || {};
    const ts = Number.isFinite(timestampMs) ? Math.max(this._nowMs, timestampMs) : this._nowMs;
    this._nowMs = ts;

    if (targetRevision !== this._targetRevisionToken) {
      return { accepted: false, completed: false, discarded: 'stale_target', state: this.state };
    }
    if (this.state === LISTENING_STATES.IDLE) {
      return { accepted: false, completed: false, discarded: 'not_listening', state: this.state };
    }
    if (this._playbackActive) {
      this._pending = null;
      this._validRun = null;
      this.state = LISTENING_STATES.PAUSED;
      return { accepted: false, completed: false, discarded: 'playback_suppressed', state: this.state };
    }
    if (ts < this._settleUntilMs) {
      this._pending = null;
      this._validRun = null;
      return { accepted: false, completed: false, discarded: 'settling', state: this.state };
    }
    if (this.state === LISTENING_STATES.PAUSED) {
      this._pending = null;
      this._validRun = null;
      return { accepted: false, completed: false, discarded: 'paused', state: this.state };
    }

    const quiet = Boolean(signal && signal.ok === false && ['silent', 'empty', 'weak'].includes(signal.reason));
    if (quiet) {
      if (this._requiresQuietReset) {
        if (this._quietSinceMs === null) this._quietSinceMs = ts;
        if (ts - this._quietSinceMs >= this.config.quietResetMs) {
          this._requiresQuietReset = false;
          this._quietSinceMs = null;
          this._validRun = null;
          this._pending = null;
          this.state = LISTENING_STATES.LISTENING;
          return { accepted: false, completed: false, discarded: 'quiet_reset', state: this.state };
        }
      }
    } else {
      this._quietSinceMs = null;
    }
    if (this._requiresQuietReset) {
      this._pending = null;
      this._validRun = null;
      this.state = LISTENING_STATES.UNRELIABLE;
      return { accepted: false, completed: false, discarded: 'needs_quiet_reset', state: this.state };
    }

    if (signal && signal.ok === false) {
      this._pending = null;
      this._validRun = null;
      this.state = LISTENING_STATES.UNRELIABLE;
      const reason = signal.reason || 'unreliable_signal';
      if (reason === 'clipped' || reason === 'mixed' || reason === 'ambiguous') {
        this._requiresQuietReset = true;
        this._quietSinceMs = null;
      }
      return { accepted: false, completed: false, discarded: reason, state: this.state };
    }
    if (typeof detectedHz !== 'number' || !Number.isFinite(detectedHz) || detectedHz <= 0 || !Number.isFinite(clarity) || clarity < this.config.minClarity) {
      this._pending = null;
      this._validRun = null;
      this.state = LISTENING_STATES.UNRELIABLE;
      return { accepted: false, completed: false, discarded: 'unreliable_pitch', state: this.state };
    }

    const unit = this._unitById.get(this.selectedUnitId);
    const delta = deltaCents(detectedHz, unit.targetHz);
    // Broad octave guard: a pitch one octave away from the target is a
    // diagnostic octave/harmonic error, never directional tuning guidance.
    if (Number.isFinite(delta) && Math.abs(Math.abs(delta) - 1200) <= this.config.octaveGuardCents) {
      this._pending = null;
      this._validRun = null;
      this._requiresQuietReset = true;
      this._quietSinceMs = null;
      this.state = LISTENING_STATES.UNRELIABLE;
      return {
        accepted: false,
        completed: false,
        discarded: 'octave_ambiguity',
        state: this.state,
        deltaCents: delta,
      };
    }
    if (!Number.isFinite(delta) || Math.abs(delta) >= this.config.maxAbsDeltaCents) {
      this._pending = null;
      this._validRun = null;
      this.state = LISTENING_STATES.UNRELIABLE;
      return {
        accepted: false,
        completed: false,
        discarded: 'implausible_pitch',
        state: this.state,
        deltaCents: delta,
      };
    }

    // Consecutive pitch-stable frames, with a bounded frame gap. Directional
    // guidance is withheld until the run passes minStableFramesForDirection,
    // so a single transient/clipped/random frame cannot claim a direction.
    if (
      !this._validRun
      || this._validRun.targetRevisionToken !== this._targetRevisionToken
      || this._validRun.unitId !== unit.unitId
      || ts - this._validRun.lastMs > this.config.maxFrameGapMs
      || Math.abs(deltaCents(detectedHz, this._validRun.lastHz)) > this.config.stabilityCents
    ) {
      this._validRun = {
        targetRevisionToken: this._targetRevisionToken,
        unitId: unit.unitId,
        lastHz: detectedHz,
        lastMs: ts,
        frames: 1,
      };
    } else {
      this._validRun.lastHz = detectedHz;
      this._validRun.lastMs = ts;
      this._validRun.frames += 1;
    }

    const tolerance = Math.min(this.config.toleranceCents, unit.toleranceCents);
    const directionState = Math.abs(delta) <= tolerance
      ? LISTENING_STATES.IN_TOLERANCE
      : (delta < 0 ? LISTENING_STATES.BELOW : LISTENING_STATES.ABOVE);

    if (directionState !== LISTENING_STATES.IN_TOLERANCE) {
      this._pending = null;
      if (this._validRun.frames < this.config.minStableFramesForDirection) {
        this.state = LISTENING_STATES.LISTENING;
        return {
          accepted: false,
          completed: false,
          discarded: 'stabilizing',
          state: this.state,
          deltaCents: delta,
          targetHz: unit.targetHz,
          unitId: unit.unitId,
        };
      }
      this.state = directionState;
      return {
        accepted: false,
        completed: false,
        state: this.state,
        direction: delta < 0 ? 'lower' : 'higher',
        deltaCents: delta,
        targetHz: unit.targetHz,
        unitId: unit.unitId,
      };
    }

    if (this._pending && (
      this._pending.unitId !== unit.unitId
      || this._pending.targetRevisionToken !== this._targetRevisionToken
      || ts < this._pending.lastMs
      || ts - this._pending.lastMs > this.config.maxEvidenceGapMs
    )) {
      this._pending = null;
    }
    if (!this._pending) {
      this._pending = {
        unitId: unit.unitId,
        targetRevisionToken: this._targetRevisionToken,
        startMs: ts,
        lastMs: ts,
        frames: 1,
      };
    } else {
      this._pending.lastMs = ts;
      this._pending.frames += 1;
    }

    this.state = LISTENING_STATES.IN_TOLERANCE;
    const stableMs = this._pending.lastMs - this._pending.startMs;
    const visible = { ...unit };
    this._lastFrame = { detectedHz, clarity, deltaCents: delta, unitId: unit.unitId };

    if (stableMs >= this.config.requiredStableMs) {
      const newlyTuned = unit.status !== UNIT_STATUS.TUNED;
      unit.status = UNIT_STATUS.TUNED;
      const completed = {
        accepted: true,
        completed: newlyTuned,
        alreadyTuned: !newlyTuned,
        state: this.state,
        direction: null,
        deltaCents: delta,
        targetHz: unit.targetHz,
        unitId: unit.unitId,
        stableMs,
        visible,
      };
      this._pending = null;
      return completed;
    }

    return {
      accepted: true,
      completed: false,
      state: this.state,
      direction: null,
      deltaCents: delta,
      targetHz: unit.targetHz,
      unitId: unit.unitId,
      stableMs,
      progressMs: stableMs,
      requiredStableMs: this.config.requiredStableMs,
      visible,
    };
  }

  recheckUnit(unitId) {
    requireCondition(this._unitById.has(unitId), 'unknown_unit');
    this._unitById.get(unitId).status = UNIT_STATUS.RECHECK;
    if (this.selectedUnitId === unitId) {
      this._pending = null;
      this._validRun = null;
      this._requiresQuietReset = false;
      this._quietSinceMs = null;
    }
    if (this.selectedUnitId === unitId && this.state === LISTENING_STATES.IN_TOLERANCE) {
      this.state = LISTENING_STATES.LISTENING;
    }
    return this.snapshot();
  }

  recheckAll() {
    for (const unit of this._units) unit.status = UNIT_STATUS.RECHECK;
    this._pending = null;
    this._validRun = null;
    this._requiresQuietReset = false;
    this._quietSinceMs = null;
    if (this.state === LISTENING_STATES.IN_TOLERANCE) this.state = LISTENING_STATES.LISTENING;
    return this.snapshot();
  }

  replaceRevision(revision) {
    this._loadRevision(revision);
    this._targetRevisionToken += 1;
    for (const unit of this._units) unit.status = UNIT_STATUS.NOT_STARTED;
    this._pending = null;
    this._validRun = null;
    this._requiresQuietReset = false;
    this._quietSinceMs = null;
    this._playbackActive = false;
    this._settleUntilMs = 0;
    this.state = LISTENING_STATES.IDLE;
    this._lastFrame = null;
    return this.snapshot();
  }

  snapshot() {
    const selectedUnit = this.selectedUnitId ? this._unitById.get(this.selectedUnitId) : null;
    const units = this._units.map((unit) => ({ ...unit }));
    const tunedCount = this._units.filter((unit) => unit.status === UNIT_STATUS.TUNED).length;
    return {
      revisionId: this.revisionId,
      targetRevisionToken: this._targetRevisionToken,
      selectedUnitId: this.selectedUnitId,
      selectedUnit: selectedUnit ? { ...selectedUnit } : null,
      state: this.state,
      lastFrame: this._lastFrame ? { ...this._lastFrame } : null,
      pendingMs: this._pending ? this._pending.lastMs - this._pending.startMs : 0,
      progress: {
        tunedCount,
        total: this._units.length,
        units,
      },
      playbackActive: this._playbackActive,
      settlingUntilMs: this._settleUntilMs,
    };
  }
}
