/**
 * DelKook tuner — single authority for pitch arithmetic and revision validation.
 *
 * Pure ES module, no DOM or Web Audio dependencies. Server validation and the
 * browser meter/reference playback consume the same contract; shared fixtures
 * in platform/tests/fixtures/tuner-tuning-cases.json keep both sides aligned.
 */

export const NATURAL_SEMITONES = Object.freeze({
  C: 0,
  D: 2,
  E: 4,
  F: 5,
  G: 7,
  A: 9,
  B: 11,
});

export const CONVENTIONAL_ACCIDENTALS = Object.freeze({
  natural: 0,
  sharp: 100,
  flat: -100,
});

export const CONFIRMED_ACCIDENTALS = Object.freeze(['koron', 'sori']);

export const PERSIAN_NATURAL_NOTES = Object.freeze({
  C: 'دو',
  D: 'ر',
  E: 'می',
  F: 'فا',
  G: 'سل',
  A: 'لا',
  B: 'سی',
});

export const PERSIAN_ACCIDENTAL_LABELS = Object.freeze({
  natural: 'بکار',
  sharp: 'دیز',
  flat: 'بمل',
  koron: 'کرن',
  sori: 'سری',
});

/**
 * Persian fixed-do display label. Accidentals are written out explicitly,
 * including بکار for natural notes.
 */
export function persianNoteLabel(target) {
  requireCondition(target && typeof target === 'object', 'invalid_target');
  requireCondition(typeof target.base_note === 'string' && Object.hasOwn(PERSIAN_NATURAL_NOTES, target.base_note), 'invalid_note');
  requireCondition(typeof target.accidental === 'string' && Object.hasOwn(PERSIAN_ACCIDENTAL_LABELS, target.accidental), 'invalid_accidental');
  return `${PERSIAN_NATURAL_NOTES[target.base_note]} ${PERSIAN_ACCIDENTAL_LABELS[target.accidental]}`;
}

export class TuningValidationError extends Error {
  constructor(code) {
    super(code);
    this.name = 'TuningValidationError';
    this.code = code;
  }
}

function requireCondition(condition, code) {
  if (!condition) throw new TuningValidationError(code);
}

function isFiniteNumber(value) {
  return typeof value === 'number' && Number.isFinite(value);
}

/**
 * Normalise a natural note + octave to a MIDI-style index (A4 = 69).
 */
export function semitoneIndex(note, octave) {
  requireCondition(typeof note === 'string' && Object.hasOwn(NATURAL_SEMITONES, note), 'invalid_note');
  requireCondition(Number.isInteger(octave) && octave >= -1 && octave <= 9, 'invalid_octave');
  return 12 * (octave + 1) + NATURAL_SEMITONES[note];
}

/**
 * Resolve one effective signed adjustment from the natural note.
 * An explicit offset replaces, never adds to, the conventional accidental.
 */
export function resolveAdjustment(accidental, explicitOffset, hasTargetHz) {
  requireCondition(typeof accidental === 'string', 'invalid_accidental');
  if (explicitOffset !== null && explicitOffset !== undefined) {
    requireCondition(isFiniteNumber(explicitOffset), 'non_finite_offset');
  }
  const offsetGiven = explicitOffset !== null && explicitOffset !== undefined;

  if (CONFIRMED_ACCIDENTALS.includes(accidental)) {
    if (offsetGiven) return { offsetCents: explicitOffset, source: 'confirmed_offset' };
    if (hasTargetHz) return { offsetCents: null, source: 'explicit_target_hz' };
    throw new TuningValidationError('confirmed_offset_required');
  }

  if (Object.hasOwn(CONVENTIONAL_ACCIDENTALS, accidental)) {
    if (offsetGiven) return { offsetCents: explicitOffset, source: 'explicit_offset' };
    return {
      offsetCents: CONVENTIONAL_ACCIDENTALS[accidental],
      source: 'conventional_accidental',
    };
  }

  throw new TuningValidationError('invalid_accidental');
}

/**
 * Resolve a unit target in Hz. Explicit targetHz wins after validation, but
 * note/octave/accidental fields are still validated so bad data fails closed.
 */
export function targetHz(target) {
  requireCondition(target && typeof target === 'object', 'invalid_target');
  const note = target.base_note;
  const octave = target.octave;
  const accidental = target.accidental;
  if (typeof note !== 'string' || typeof octave !== 'number' || typeof accidental !== 'string') {
    // Fall through to the individual validators for a stable error code.
  }
  const index = semitoneIndex(note, typeof octave === 'number' && Number.isInteger(octave) ? octave : -999);
  const hasTargetHz = target.target_hz !== null && target.target_hz !== undefined;
  const explicitOffset = target.offset_cents === null || target.offset_cents === undefined
    ? null
    : target.offset_cents;
  // Basic type check before numeric use.
  requireCondition(explicitOffset === null || isFiniteNumber(explicitOffset), 'non_finite_offset');
  const a4 = target.a4_hz === null || target.a4_hz === undefined ? 440 : target.a4_hz;
  requireCondition(isFiniteNumber(a4) && a4 > 0, 'invalid_a4');

  let explicitHz = null;
  if (hasTargetHz) {
    requireCondition(typeof target.target_hz === 'number' && Number.isFinite(target.target_hz), 'invalid_target_hz');
    explicitHz = target.target_hz;
    requireCondition(explicitHz > 0, 'invalid_target_hz');
  }

  resolveAdjustment(accidental, explicitOffset, hasTargetHz);
  if (hasTargetHz) return explicitHz;

  const adjustment = resolveAdjustment(accidental, explicitOffset, false);
  return a4 * 2 ** ((index - 69 + adjustment.offsetCents / 100) / 12);
}

/**
 * Delta in cents: positive means detected is sharper than target.
 */
export function deltaCents(detectedHz, targetFrequencyHz) {
  requireCondition(isFiniteNumber(detectedHz) && detectedHz > 0, 'invalid_frequency');
  requireCondition(isFiniteNumber(targetFrequencyHz) && targetFrequencyHz > 0, 'invalid_frequency');
  return 1200 * Math.log2(detectedHz / targetFrequencyHz);
}

/**
 * Validate a complete preset revision and return resolved target Hz per unit.
 */
export function validatePresetRevision(revision, expectedUnitCount = 4) {
  requireCondition(revision && typeof revision === 'object', 'invalid_revision');
  const required = ['instrument_variant', 'mode_id', 'preset_id', 'revision_id', 'units', 'allowed_tolerances_cents'];
  for (const key of required) {
    requireCondition(Object.hasOwn(revision, key), `revision_missing_${key}`);
  }
  requireCondition(typeof revision.instrument_variant === 'string' && revision.instrument_variant !== '', 'invalid_instrument_variant');
  requireCondition(typeof revision.mode_id === 'string' && revision.mode_id !== '', 'invalid_mode_id');
  requireCondition(typeof revision.preset_id === 'string' && revision.preset_id !== '', 'invalid_preset_id');
  requireCondition(typeof revision.revision_id === 'string' && revision.revision_id !== '', 'invalid_revision_id');
  requireCondition(Array.isArray(revision.units) && revision.units.length === expectedUnitCount, 'unit_coverage_mismatch');

  const expected = revision.expected_unit_count === undefined ? expectedUnitCount : revision.expected_unit_count;
  requireCondition(expected === expectedUnitCount, 'expected_unit_count_mismatch');

  requireCondition(Array.isArray(revision.allowed_tolerances_cents) && revision.allowed_tolerances_cents.length > 0, 'missing_allowed_tolerances');
  const allowedTolerances = revision.allowed_tolerances_cents.map((tolerance) => {
    requireCondition(isFiniteNumber(tolerance) && tolerance > 0 && tolerance <= 100, 'invalid_tolerance');
    return tolerance;
  });

  const minHz = revision.approved_min_hz === undefined ? 20 : revision.approved_min_hz;
  const maxHz = revision.approved_max_hz === undefined ? 2000 : revision.approved_max_hz;
  requireCondition(isFiniteNumber(minHz) && isFiniteNumber(maxHz) && minHz > 0 && maxHz > minHz, 'invalid_frequency_range');

  const unitIds = new Set();
  const resolved = {};
  for (const unit of revision.units) {
    requireCondition(unit && typeof unit === 'object', 'invalid_unit');
    for (const key of ['unit_id', 'peg_id', 'display_label', 'target', 'tolerance_cents']) {
      requireCondition(Object.hasOwn(unit, key) && unit[key] !== '' && unit[key] !== null && unit[key] !== undefined, `unit_missing_${key}`);
    }
    requireCondition(typeof unit.unit_id === 'string' && !unitIds.has(unit.unit_id), 'duplicate_unit_id');
    unitIds.add(unit.unit_id);
    requireCondition(typeof unit.peg_id === 'string' && unit.peg_id !== '', 'invalid_peg_id');
    requireCondition(isFiniteNumber(unit.tolerance_cents), 'invalid_tolerance');
    requireCondition(allowedTolerances.includes(unit.tolerance_cents), 'tolerance_not_allowed');
    requireCondition(unit.target && typeof unit.target === 'object', 'invalid_target');
    requireCondition(unit.target.teacher_approved === true, 'target_not_teacher_approved');
    const unitMinHz = unit.min_hz === undefined || unit.min_hz === null ? minHz : unit.min_hz;
    const unitMaxHz = unit.max_hz === undefined || unit.max_hz === null ? maxHz : unit.max_hz;
    requireCondition(isFiniteNumber(unitMinHz) && isFiniteNumber(unitMaxHz) && unitMinHz > 0 && unitMaxHz > unitMinHz, 'invalid_unit_frequency_range');
    requireCondition(unitMinHz >= minHz && unitMaxHz <= maxHz, 'unit_range_outside_approved_range');
    const hz = targetHz(unit.target);
    requireCondition(Number.isFinite(hz) && hz >= unitMinHz && hz <= unitMaxHz, 'target_outside_approved_range');
    resolved[unit.unit_id] = hz;
  }
  requireCondition(Object.keys(resolved).length === expectedUnitCount, 'unit_coverage_mismatch');
  return resolved;
}
