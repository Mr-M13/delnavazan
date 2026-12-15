(() => {
    'use strict';
    const { convertWallClock } = require('../src/Admin/Assets/academy-tab.js');
    const assert = (condition, message) => {
        if (!condition) throw new Error(message);
    };

    // Brisbane 04:00 on 13 Dec 2026 is 18:00 UTC on 12 Dec, which is 21:30
    // Tehran on 12 Dec: crossing midnight in the opposite direction.
    let converted = convertWallClock('2026-12-13', '04:00', 'Australia/Brisbane', 'Asia/Tehran');
    assert(converted && converted.date === '2026-12-12' && converted.time === '21:30', 'Brisbane to Tehran across midnight must preserve the instant');

    // Tehran 23:30 is 20:00 UTC, which is 06:00 the next day in Brisbane.
    converted = convertWallClock('2026-12-12', '23:30', 'Asia/Tehran', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-12-13' && converted.time === '06:00', 'Tehran to Brisbane across midnight must preserve the instant');

    converted = convertWallClock('2026-12-12', '09:00', 'Australia/Brisbane', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-12-12' && converted.time === '09:00', 'An unchanged zone must keep the wall clock');

    assert(convertWallClock('', '09:00', 'Australia/Brisbane', 'Asia/Tehran') === null, 'Missing date must fail closed');
    assert(convertWallClock('2026-12-12', '', 'Australia/Brisbane', 'Asia/Tehran') === null, 'Missing time must fail closed');
    assert(convertWallClock('2026-12-12', '09:00', 'Not/AZone', 'Asia/Tehran') === null, 'An invalid zone must fail closed');
    assert(convertWallClock('2026-03-08', '02:30', 'America/New_York', 'UTC') === null, 'A DST gap must fail closed');
    assert(convertWallClock('2026-02-30', '12:00', 'Australia/Brisbane', 'UTC') === null, 'An impossible calendar date must fail closed');
    assert(convertWallClock('2026-12-12', '24:00', 'Australia/Brisbane', 'UTC') === null, 'An impossible wall-clock hour must fail closed');

    // DST-sensitive cases: Brisbane has no daylight saving; Sydney/New York do. A spring-forward
    // gap is not a real instant and fails closed. A repeated autumn wall clock resolves to the
    // first occurrence and must round-trip to the same instant; neither may drift Brisbane.
    assert(convertWallClock('2026-10-04', '02:30', 'Australia/Sydney', 'UTC') === null, 'A Sydney spring-forward gap must fail closed');
    converted = convertWallClock('2026-10-04', '03:30', 'Australia/Sydney', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-10-04' && converted.time === '02:30', 'Sydney AEDT must be one hour ahead of Brisbane AEST during DST');
    converted = convertWallClock('2026-04-05', '02:30', 'Australia/Sydney', 'UTC');
    assert(converted && converted.date === '2026-04-04' && converted.time === '15:30', 'A Sydney repeated autumn hour must resolve to its first instantaneous occurrence (AEDT, 15:30 UTC)');
    converted = convertWallClock('2026-04-05', '02:30', 'Australia/Sydney', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-04-05' && converted.time === '01:30', 'The Sydney first autumn occurrence (AEDT) must appear as 01:30 AEST in Brisbane');

    converted = convertWallClock('2026-11-01', '01:30', 'America/New_York', 'UTC');
    assert(converted && converted.date === '2026-11-01' && converted.time === '05:30', 'A New York repeated autumn hour must resolve to EDT (the first occurrence)');
    converted = convertWallClock('2026-11-01', '02:30', 'America/New_York', 'UTC');
    assert(converted && converted.date === '2026-11-01' && converted.time === '07:30', 'After the New York fall-back the standard offset must apply');
    converted = convertWallClock('2026-03-08', '03:30', 'America/New_York', 'UTC');
    assert(converted && converted.date === '2026-03-08' && converted.time === '07:30', 'After the New York spring-forward the daylight offset must apply');

    // Tehran has observed no daylight saving since 2022: both equinoxes keep the same offset in 2026.
    converted = convertWallClock('2026-03-21', '12:00', 'Asia/Tehran', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-03-21' && converted.time === '18:30', 'March Tehran must stay on +03:30 with no DST shift');
    converted = convertWallClock('2026-09-21', '12:00', 'Asia/Tehran', 'Australia/Brisbane');
    assert(converted && converted.date === '2026-09-21' && converted.time === '18:30', 'September Tehran must keep the same +03:30 offset');

    console.log('Academy timezone unit passed');
})();
