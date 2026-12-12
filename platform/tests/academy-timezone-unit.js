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

    console.log('Academy timezone unit passed');
})();
