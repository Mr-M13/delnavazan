/**
 * Pure Phase 2 Setar pilot model: validated catalogue projection, separate
 * musical-mode and preset selection, compatibility clearing, note rows,
 * Persian fixed-do labels and progress formatting. No DOM or audio access.
 */

import {
  persianNoteLabel,
  targetHz,
  validatePresetRevision,
} from './tuning-math.js';

export class PilotModelError extends Error {
  constructor(code) {
    super(code);
    this.name = 'PilotModelError';
    this.code = code;
  }
}

function requireModel(condition, code) {
  if (!condition) throw new PilotModelError(code);
}

const PERSIAN_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

export function toPersianDigits(value) {
  return String(value).replace(/[0-9]/g, (digit) => PERSIAN_DIGITS[Number(digit)]);
}

export function formatProgressFa(tunedCount, total) {
  return `${toPersianDigits(tunedCount)} از ${toPersianDigits(total)} سیم کوک شده`;
}

export function noteLabelFa(target) {
  return persianNoteLabel(target);
}

export function octaveForHz(frequencyHz) {
  if (typeof frequencyHz !== 'number' || !Number.isFinite(frequencyHz) || frequencyHz <= 0) return null;
  const midi = 69 + 12 * Math.log2(frequencyHz / 440);
  return Math.floor((midi + 1e-6) / 12) - 1;
}

export function formatNumericReading(value, digits = 2) {
  if (typeof value !== 'number' || !Number.isFinite(value)) return '—';
  const fixed = value.toFixed(digits);
  return fixed === '-0.00' || fixed === '-0.0' ? fixed.slice(1) : fixed;
}

function validateRevisionProjection(preset, variantId) {
  requireModel(preset && typeof preset === 'object', 'invalid_preset');
  requireModel(typeof preset.preset_id === 'string' && preset.preset_id !== '', 'invalid_preset_id');
  requireModel(typeof preset.name_fa === 'string' && preset.name_fa !== '', 'invalid_preset_name');
  requireModel(preset.revision && typeof preset.revision === 'object', 'missing_revision');
  const revision = preset.revision;
  requireModel(revision.instrument_variant === variantId, 'revision_variant_mismatch');
  requireModel(revision.preset_id === preset.preset_id, 'revision_preset_mismatch');
  requireModel(revision.revision_id === preset.revision_id, 'revision_identity_mismatch');
  const resolved = validatePresetRevision(revision, 4);
  const units = revision.units.map((unit) => {
    const computed = targetHz(unit.target);
    if (typeof unit.resolved_hz === 'number') {
      const relative = Math.abs(unit.resolved_hz - computed) / computed;
      requireModel(relative <= 1e-9, 'server_browser_frequency_mismatch');
    }
    return {
      unitId: unit.unit_id,
      pegId: unit.peg_id,
      displayLabel: unit.display_label,
      noteLabelFa: persianNoteLabel(unit.target),
      targetHz: resolved[unit.unit_id],
      toleranceCents: unit.tolerance_cents,
      target: unit.target,
    };
  });
  return {
    presetId: preset.preset_id,
    nameFa: preset.name_fa,
    revisionId: revision.revision_id,
    revision,
    units,
  };
}

export function validateCatalogueProjection(catalogue) {
  requireModel(catalogue && typeof catalogue === 'object', 'invalid_catalogue');
  requireModel(catalogue.teacher_approved === true, 'catalogue_not_teacher_approved');
  const instrument = catalogue.instrument;
  requireModel(instrument && instrument.preselected === true, 'instrument_not_preselected');
  requireModel(instrument.string_count === 4, 'unsupported_variant_string_count');
  requireModel(typeof instrument.variant_id === 'string' && instrument.variant_id !== '', 'invalid_variant_id');
  requireModel(Array.isArray(catalogue.modes) && catalogue.modes.length > 0, 'modes_missing');
  const modeIds = new Set();
  const presetIds = new Set();
  const revisionIds = new Set();
  let variantMapping = null;
  const modes = catalogue.modes.map((mode) => {
    requireModel(mode && typeof mode.mode_id === 'string' && mode.mode_id !== '' && !modeIds.has(mode.mode_id), 'invalid_or_duplicate_mode_id');
    requireModel(typeof mode.name_fa === 'string' && mode.name_fa !== '', 'mode_missing_name');
    requireModel(Array.isArray(mode.presets) && mode.presets.length > 0, 'presets_missing');
    modeIds.add(mode.mode_id);
    const presets = mode.presets.map((preset) => {
      const validated = validateRevisionProjection(preset, instrument.variant_id);
      requireModel(preset.revision.mode_id === mode.mode_id, 'revision_mode_mismatch');
      requireModel(!presetIds.has(validated.presetId), 'duplicate_preset_id');
      requireModel(!revisionIds.has(validated.revisionId), 'duplicate_revision_id');
      presetIds.add(validated.presetId);
      revisionIds.add(validated.revisionId);
      const mapping = validated.units.map((unit) => `${unit.unitId}=>${unit.pegId}`).sort().join('|');
      if (variantMapping === null) {
        variantMapping = mapping;
      } else {
        requireModel(variantMapping === mapping, 'unstable_unit_peg_mapping');
      }
      return validated;
    });
    return { modeId: mode.mode_id, nameFa: mode.name_fa, presets };
  });
  const copy = catalogue.copy || {};
  const illustration = catalogue.illustration || {};
  requireModel(copy.teacher_reviewed === true, 'copy_not_teacher_reviewed');
  requireModel(illustration.reviewed === true && illustration.orientation === 'fixed', 'illustration_not_reviewed');
  requireModel(typeof illustration.perspective_fa === 'string' && illustration.perspective_fa !== '', 'illustration_missing_perspective');
  return {
    teacherApproved: true,
    instrument: {
      instrumentId: instrument.instrument_id,
      catalogueSlug: instrument.catalogue_slug || null,
      variantId: instrument.variant_id,
      nameFa: instrument.name_fa,
      variantNameFa: instrument.variant_name_fa,
      preselected: true,
      stringCount: instrument.string_count,
    },
    illustration: {
      perspectiveFa: illustration.perspective_fa,
      orientation: 'fixed',
      reviewed: true,
    },
    copy: {
      isolatedString: copy.isolated_string,
      verifyStringPeg: copy.verify_string_peg,
      teacherReviewed: true,
    },
    modes,
  };
}

export class PilotModel {
  constructor(catalogue) {
    const validated = validateCatalogueProjection(catalogue);
    this.catalogue = validated;
    this.selectedModeId = validated.modes[0].modeId;
    this.selectedPresetId = null;
    this.selectedUnitId = null;
    const firstPreset = this._firstPresetForMode(this.selectedModeId);
    if (firstPreset) this.selectPreset(firstPreset.presetId);
  }

  _firstPresetForMode(modeId) {
    const mode = this.catalogue.modes.find((item) => item.modeId === modeId);
    return mode && mode.presets.length > 0 ? mode.presets[0] : null;
  }

  getModes() {
    return this.catalogue.modes.map((mode) => ({ modeId: mode.modeId, nameFa: mode.nameFa }));
  }

  getPresetsForSelectedMode() {
    const mode = this.catalogue.modes.find((item) => item.modeId === this.selectedModeId);
    return mode ? mode.presets.map((preset) => ({
      presetId: preset.presetId,
      nameFa: preset.nameFa,
      revisionId: preset.revisionId,
    })) : [];
  }

  getSelectedMode() {
    return this.catalogue.modes.find((item) => item.modeId === this.selectedModeId) || null;
  }

  getSelectedPreset() {
    if (!this.selectedPresetId) return null;
    const mode = this.getSelectedMode();
    return mode ? mode.presets.find((preset) => preset.presetId === this.selectedPresetId) || null : null;
  }

  selectMode(modeId) {
    const targetMode = this.catalogue.modes.find((item) => item.modeId === modeId);
    requireModel(Boolean(targetMode), 'unknown_mode');
    if (modeId === this.selectedModeId) return { ...this.snapshot(), presetCleared: false };
    this.selectedModeId = modeId;
    const currentPresetCompatible = targetMode.presets.some((preset) => preset.presetId === this.selectedPresetId);
    let presetCleared = false;
    if (!currentPresetCompatible && this.selectedPresetId !== null) {
      this.selectedPresetId = null;
      this.selectedUnitId = null;
      presetCleared = true;
    }
    return { ...this.snapshot(), presetCleared };
  }

  selectPreset(presetId) {
    const mode = this.getSelectedMode();
    const preset = mode ? mode.presets.find((item) => item.presetId === presetId) : null;
    requireModel(Boolean(preset), 'incompatible_preset');
    this.selectedPresetId = presetId;
    if (!preset.units.some((unit) => unit.unitId === this.selectedUnitId)) {
      this.selectedUnitId = preset.units[0].unitId;
    }
    return this.snapshot();
  }

  selectUnit(unitId) {
    const preset = this.getSelectedPreset();
    requireModel(Boolean(preset), 'preset_not_selected');
    requireModel(preset.units.some((unit) => unit.unitId === unitId), 'unknown_unit');
    this.selectedUnitId = unitId;
    return this.snapshot();
  }

  snapshot() {
    const mode = this.getSelectedMode();
    const preset = this.getSelectedPreset();
    return {
      instrument: this.catalogue.instrument,
      illustration: this.catalogue.illustration,
      copy: this.catalogue.copy,
      modes: this.getModes(),
      presets: this.getPresetsForSelectedMode(),
      selectedModeId: this.selectedModeId,
      selectedPresetId: this.selectedPresetId,
      requiresExplicitPreset: preset === null,
      selectedRevisionId: preset ? preset.revisionId : null,
      revision: preset ? preset.revision : null,
      units: preset ? preset.units.map((unit) => ({ ...unit })) : [],
      selectedUnitId: this.selectedUnitId,
      selectedUnit: preset && this.selectedUnitId
        ? { ...preset.units.find((unit) => unit.unitId === this.selectedUnitId) }
        : null,
    };
  }
}

export function createPilotModel(catalogue) {
  return new PilotModel(catalogue);
}
