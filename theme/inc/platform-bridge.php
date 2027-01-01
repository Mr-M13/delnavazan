<?php
/**
 * First-party presentation adapter for Delnavazan Platform portal reads.
 *
 * The Platform remains the authority. This file only translates canonical,
 * already-authorised read models into Theme display models.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function dzn_theme_platform_portal_service() {
	$class = '\\Delnavazan\\Platform\\Portals\\PortalAuthenticatedReadService';
	if ( ! class_exists( $class ) ) { return null; }
	$resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
	return null !== $resolver ? new $class( $resolver ) : new $class();
}

function dzn_theme_platform_user_identity() {
	$user = wp_get_current_user();
	$name = trim( (string) $user->display_name );
	if ( '' === $name ) { $name = trim( (string) $user->user_login ); }
	$first = trim( (string) $user->first_name );
	if ( '' === $first ) {
		$parts = preg_split( '/\\s+/u', $name );
		$first = (string) ( $parts[0] ?? $name );
	}
	return array( 'full_name' => $name, 'first_name' => $first, 'email' => (string) $user->user_email );
}

function dzn_theme_platform_utc_timestamp( $utc ) {
	$value = trim( (string) $utc );
	if ( '' === $value ) { return false; }
	$timestamp = strtotime( $value . ' UTC' );
	return $timestamp ?: false;
}

function dzn_theme_platform_local_time( $utc, $format ) {
	$timestamp = dzn_theme_platform_utc_timestamp( $utc );
	return $timestamp ? wp_date( $format, $timestamp, wp_timezone() ) : '';
}

function dzn_theme_platform_zoned_time( $utc, $format, $timezone ) {
	$timestamp = dzn_theme_platform_utc_timestamp( $utc );
	if ( ! $timestamp ) { return ''; }
	try { $zone = new DateTimeZone( (string) $timezone ); } catch ( Throwable ) { $zone = wp_timezone(); }
	return wp_date( $format, $timestamp, $zone );
}

/**
 * A validated presentation calendar selection.
 *
 * Calendar selection is deliberately independent from timezone selection: changing either
 * preference only changes presentation and never the stored UTC instant.
 */
function dzn_theme_platform_calendar_preference( $calendar, $locale = '' ) {
	$calendar = strtolower( trim( (string) $calendar ) );
	$locale   = trim( (string) $locale );
	if ( in_array( $calendar, array( 'gregorian', 'persian' ), true ) ) { return $calendar; }
	// `auto` follows the portal's configured Gregorian presentation. A Student who wants the
	// Persian calendar must select it explicitly; timezone never silently changes the calendar.
	return 'gregorian';
}

/**
 * Format one canonical UTC instant with ICU, never with manual date arithmetic.
 *
 * Persian always uses the Persian calendar and Persian (fa_IR) month/weekday vocabulary, even
 * when the configured locale is not Persian. Gregorian honours the configured locale. The
 * IANA timezone is supplied independently from the calendar preference.
 *
 * @param string $utc      Canonical `Y-m-d H:i:s` UTC instant.
 * @param string $timezone IANA timezone used for presentation only.
 * @param string $calendar persian|gregorian.
 * @param string $locale   Configured locale, e.g. fa_IR or en_AU.
 * @param string $kind     date|datetime|time|month_day|weekday_month_day.
 */
function dzn_theme_platform_calendar_time( $utc, $timezone, $calendar, $locale = '', $kind = 'date' ) {
	$timestamp = dzn_theme_platform_utc_timestamp( $utc );
	if ( ! $timestamp ) { return ''; }
	$calendar = dzn_theme_platform_calendar_preference( $calendar, $locale );
	$locale   = trim( (string) $locale );
	$patterns = array(
		'date'              => 'EEEE d MMMM y',
		'month_day'         => 'd MMMM',
		'weekday_month_day' => 'EEEE d MMMM',
		'datetime'          => 'EEEE d MMMM y، H:mm',
		'date_time_short'   => 'd MMMM، H:mm',
		'time'              => 'H:mm',
		'year_month'        => 'MMMM y',
	);
	$pattern = $patterns[ $kind ] ?? $patterns['date'];
	try {
		$zone = new DateTimeZone( (string) $timezone );
	} catch ( Throwable ) {
		$zone = wp_timezone();
	}
	if ( 'persian' === $calendar ) {
		$persian = dzn_theme_platform_persian_date( $timestamp, $zone, $kind );
		if ( '' !== $persian ) { return $persian; }
	}
	if ( class_exists( 'IntlDateFormatter' ) ) {
		$format_locale = '' !== $locale ? $locale . '@calendar=gregorian' : 'en_AU@calendar=gregorian';
		try {
			$formatter = new IntlDateFormatter( $format_locale, IntlDateFormatter::FULL, IntlDateFormatter::NONE, $zone->getName(), IntlDateFormatter::GREGORIAN );
			$formatter->setPattern( $pattern );
			$formatted = $formatter->format( ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone ) );
			if ( is_string( $formatted ) && '' !== $formatted ) { return $formatted; }
		} catch ( Throwable ) {
			// Fall through to the WordPress formatter only when ICU cannot format this instant.
		}
	}
	// Defensive fallback for hosts without ext-intl. The canonical instant and timezone are
	// still correct, but a production host must provide ext-intl for Persian month names.
	$fallback = array(
		'date' => 'l j F Y', 'month_day' => 'j F', 'weekday_month_day' => 'l j F',
		'datetime' => 'l j F Y، H:i', 'date_time_short' => 'j F، H:i', 'time' => 'H:i', 'year_month' => 'F Y',
	);
	return wp_date( $fallback[ $kind ] ?? $fallback['date'], $timestamp, $zone );
}

/** Persian digits without relying on ICU locale data being installed. */
function dzn_theme_platform_persian_digits( $value ) {
	return strtr( (string) $value, array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ) );
}

/**
 * Where one past occurrence sat inside its Term.
 *
 * The Portal read attaches live Term counters (completed / remaining for the whole Term). Those
 * belong to the current class card only: replaying them on a history row printed the same moving
 * "۲ از ۱۲ جلسه" under every past class of that Term. A history row reports its own sequence
 * instead, and legacy introductions (no Term, no sequence) report nothing.
 */
function dzn_theme_platform_term_position_label( $sequence, $total ) {
	$sequence = (int) $sequence;
	$total = (int) $total;
	if ( $sequence < 1 || $total < 1 || $sequence > $total ) { return ''; }
	return 'جلسهٔ ' . dzn_theme_platform_persian_digits( $sequence ) . ' از ' . dzn_theme_platform_persian_digits( $total );
}

/**
 * Persian-calendar presentation from IntlCalendar fields.
 *
 * The calendar conversion is ICU's; the Persian month/weekday vocabulary and digits are fixed
 * application vocabulary so a host with a reduced ICU locale data set still renders correctly.
 */
function dzn_theme_platform_persian_date( $timestamp, DateTimeZone $zone, $kind = 'date' ) {
	if ( ! class_exists( 'IntlCalendar' ) ) { return ''; }
	$months = array( 1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر', 5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان', 9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند' );
	$weekdays = array( 1 => 'یکشنبه', 2 => 'دوشنبه', 3 => 'سه‌شنبه', 4 => 'چهارشنبه', 5 => 'پنجشنبه', 6 => 'جمعه', 7 => 'شنبه' );
	try {
		$calendar = IntlCalendar::createInstance( $zone, '@calendar=persian' );
		$calendar->setTime( (int) $timestamp * 1000 );
		$year = (int) $calendar->get( IntlCalendar::FIELD_YEAR );
		$month = (int) $calendar->get( IntlCalendar::FIELD_MONTH ) + 1;
		$day = (int) $calendar->get( IntlCalendar::FIELD_DAY_OF_MONTH );
		$weekday = (int) $calendar->get( IntlCalendar::FIELD_DAY_OF_WEEK );
		$hour = (int) $calendar->get( IntlCalendar::FIELD_HOUR_OF_DAY );
		$minute = (int) $calendar->get( IntlCalendar::FIELD_MINUTE );
	} catch ( Throwable ) {
		return '';
	}
	$day_text = dzn_theme_platform_persian_digits( $day );
	$month_text = $months[ $month ] ?? '';
	$weekday_text = $weekdays[ $weekday ] ?? '';
	$year_text = dzn_theme_platform_persian_digits( $year );
	$time_text = dzn_theme_platform_persian_digits( sprintf( '%02d:%02d', $hour, $minute ) );
	$formatted = array(
		'date' => $weekday_text . ' ' . $day_text . ' ' . $month_text . ' ' . $year_text,
		'month_day' => $day_text . ' ' . $month_text,
		'weekday_month_day' => $weekday_text . ' ' . $day_text . ' ' . $month_text,
		'datetime' => $weekday_text . ' ' . $day_text . ' ' . $month_text . ' ' . $year_text . '، ' . $time_text,
		'date_time_short' => $day_text . ' ' . $month_text . '، ' . $time_text,
		'time' => $time_text,
		'year_month' => $month_text . ' ' . $year_text,
	);
	return trim( (string) ( $formatted[ $kind ] ?? $formatted['date'] ) );
}

/**
 * The teacher's current local day and the following 30 local calendar days.
 *
 * Boundaries are constructed in the teacher's IANA timezone, so a DST transition changes the
 * number of elapsed UTC seconds without moving a wall-clock boundary. The returned instants
 * are canonical UTC strings suitable for a bounded server-side read.
 *
 * @return array{today_start:string,tomorrow_start:string,upcoming_end:string,today_end:string}
 */
function dzn_theme_platform_teacher_day_window( $timezone, $now = null ) {
	$now = null === $now ? time() : (int) $now;
	try { $zone = new DateTimeZone( (string) $timezone ); } catch ( Throwable ) { $zone = wp_timezone(); }
	$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0, 0 );
	$tomorrow = $today->modify( '+1 day' );
	$upcoming_end = $today->modify( '+31 days' );
	$utc = new DateTimeZone( 'UTC' );
	return array(
		'today_start'    => $today->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		'today_end'      => $tomorrow->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		'tomorrow_start' => $tomorrow->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		'upcoming_end'   => $upcoming_end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
	);
}

/** Local calendar date part of a canonical instant, as a stable `Y-m-d` key. */
function dzn_theme_platform_local_date_key( $utc, $timezone ) {
	return dzn_theme_platform_zoned_time( $utc, 'Y-m-d', $timezone );
}

/**
 * Persian calendar parts for a presentation date picker, derived by ICU (never by hand).
 *
 * @return array{year:int,month:int,day:int}|null
 */
function dzn_theme_platform_jalali_parts( $utc, $timezone ) {
	$timestamp = dzn_theme_platform_utc_timestamp( $utc );
	if ( ! $timestamp || ! class_exists( 'IntlCalendar' ) ) { return null; }
	try {
		$zone = new DateTimeZone( (string) $timezone );
		$calendar = IntlCalendar::createInstance( $zone, '@calendar=persian' );
		$calendar->setTime( $timestamp * 1000 );
		return array(
			'year'  => (int) $calendar->get( IntlCalendar::FIELD_YEAR ),
			'month' => (int) $calendar->get( IntlCalendar::FIELD_MONTH ) + 1,
			'day'   => (int) $calendar->get( IntlCalendar::FIELD_DAY_OF_MONTH ),
		);
	} catch ( Throwable ) {
		return null;
	}
}

/**
 * Persian calendar parts for a Gregorian local wall date, derived by ICU.
 *
 * The wall date is interpreted at local noon in the given IANA timezone so a
 * DST transition never moves the calendar day. This is presentation-only and
 * never changes a canonical UTC instant.
 *
 * @return array{year:int,month:int,day:int}|null
 */
function dzn_theme_platform_jalali_from_local_date( $date, $timezone ) {
	$date = trim( (string) $date );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! class_exists( 'IntlCalendar' ) ) { return null; }
	try {
		$zone = new DateTimeZone( (string) $timezone );
		$local = DateTimeImmutable::createFromFormat( '!Y-m-d 12:00:00', $date . ' 12:00:00', $zone );
		if ( ! $local || $local->format( 'Y-m-d' ) !== $date ) { return null; }
		$calendar = IntlCalendar::createInstance( $zone, '@calendar=persian' );
		$calendar->setTime( (int) $local->getTimestamp() * 1000 );
		return array(
			'year'  => (int) $calendar->get( IntlCalendar::FIELD_YEAR ),
			'month' => (int) $calendar->get( IntlCalendar::FIELD_MONTH ) + 1,
			'day'   => (int) $calendar->get( IntlCalendar::FIELD_DAY_OF_MONTH ),
		);
	} catch ( Throwable ) {
		return null;
	}
}

/**
 * A machine-readable UTC instant for `<time datetime>`.
 *
 * Platform reads use `Y-m-d H:i:s`; HTML expects an ISO 8601 instant. The
 * conversion is display-only and never changes the stored value.
 */
function dzn_theme_platform_iso_instant( $utc ) {
	$value = trim( (string) $utc );
	if ( '' === $value ) { return ''; }
	$value = str_replace( ' ', 'T', $value );
	return str_ends_with( $value, 'Z' ) ? $value : $value . 'Z';
}

/**
 * A human timezone label that always retains the exact IANA identifier.
 *
 * The identifier is kept beside the label so DST and scheduling remain
 * unambiguous; the label exists so a learner does not have to read
 * "Australia/Brisbane" as their interface language.
 */
function dzn_theme_platform_timezone_label( $timezone ) {
	$timezone = trim( (string) $timezone );
	if ( '' === $timezone ) { return ''; }
	$labels = array(
		'Asia/Tehran'        => 'تهران',
		'Australia/Brisbane' => 'بریزبن',
		'Australia/Sydney'   => 'سیدنی',
		'Australia/Melbourne'=> 'ملبورن',
		'Australia/Perth'    => 'پرت',
		'Australia/Adelaide' => 'آدلاید',
		'Europe/London'      => 'لندن',
		'Europe/Berlin'      => 'برلین',
		'Europe/Paris'       => 'پاریس',
		'Europe/Amsterdam'   => 'آمستردام',
		'America/Toronto'    => 'تورنتو',
		'America/Vancouver'  => 'ونکوور',
		'America/New_York'   => 'نیویورک',
		'America/Los_Angeles'=> 'لس‌آنجلس',
		'Asia/Dubai'         => 'دبی',
		'Asia/Istanbul'      => 'استانبول',
		'UTC'                => 'UTC',
	);
	$label = $labels[ $timezone ] ?? '';
	return '' !== $label ? $label . ' · ' . $timezone : $timezone;
}

/**
 * Persian full country name for a stored ISO country code.
 *
 * The Teacher needs the Student's country as context, not an ISO token. ICU is used when it is
 * available; the fixed vocabulary covers Delnavazan's booking regions even on reduced-ICU hosts.
 */
function dzn_theme_platform_country_label( $code ) {
	$code = strtoupper( trim( (string) $code ) );
	if ( '' === $code ) { return ''; }
	$labels = array(
		'AU' => 'استرالیا', 'NZ' => 'نیوزیلند', 'US' => 'ایالات متحده', 'CA' => 'کانادا',
		'GB' => 'بریتانیا', 'UK' => 'بریتانیا', 'IE' => 'ایرلند', 'DE' => 'آلمان',
		'FR' => 'فرانسه', 'NL' => 'هلند', 'ES' => 'اسپانیا', 'IT' => 'ایتالیا',
		'AT' => 'اتریش', 'BE' => 'بلژیک', 'PT' => 'پرتغال', 'FI' => 'فنلاند',
		'GR' => 'یونان', 'LU' => 'لوکزامبورگ', 'CY' => 'قبرس', 'SK' => 'اسلواکی',
		'SI' => 'اسلوونی', 'EE' => 'استونی', 'LV' => 'لتونی', 'LT' => 'لیتوانی',
		'SE' => 'سوئد', 'NO' => 'نروژ', 'DK' => 'دانمارک', 'CH' => 'سوئیس',
		'IR' => 'ایران', 'TR' => 'ترکیه', 'AE' => 'امارات متحدهٔ عربی', 'SA' => 'عربستان سعودی',
		'QA' => 'قطر', 'KW' => 'کویت', 'BH' => 'بحرین', 'OM' => 'عمان',
		'IQ' => 'عراق', 'AF' => 'افغانستان', 'PK' => 'پاکستان', 'IN' => 'هند',
		'LB' => 'لبنان', 'JO' => 'اردن', 'EG' => 'مصر', 'ZA' => 'آفریقای جنوبی',
		'BR' => 'برزیل', 'AR' => 'آرژانتین', 'MX' => 'مکزیک', 'JP' => 'ژاپن',
		'KR' => 'کرهٔ جنوبی', 'CN' => 'چین', 'SG' => 'سنگاپور', 'MY' => 'مالزی',
		'ID' => 'اندونزی', 'TH' => 'تایلند',
	);
	if ( isset( $labels[ $code ] ) ) { return $labels[ $code ]; }
	if ( class_exists( 'Locale' ) && strlen( $code ) === 2 ) {
		try {
			$localized = \Locale::getDisplayRegion( 'und-' . $code, 'fa' );
			if ( is_string( $localized ) && '' !== trim( $localized ) && 0 !== strcasecmp( trim( $localized ), $code ) ) { return trim( $localized ); }
		} catch ( Throwable $e ) {
			// Fall through to the code only when the host cannot localise this region.
		}
	}
	return $code;
}

/**
 * Ordered country options (ISO-2 code => Persian name) for the teacher and
 * booking country selects. Iran is first because it is the default for a new
 * Teacher; the academy's served regions follow, then the wider diaspora the
 * portal accepts. Every value is a valid ISO-2 code the server accepts.
 *
 * @return array<string,string>
 */
function dzn_theme_platform_country_options() {
	return array(
		'IR' => 'ایران', 'AU' => 'استرالیا', 'NZ' => 'نیوزیلند', 'US' => 'ایالات متحده', 'CA' => 'کانادا',
		'GB' => 'بریتانیا', 'DE' => 'آلمان', 'FR' => 'فرانسه', 'SE' => 'سوئد', 'TR' => 'ترکیه',
		'AE' => 'امارات متحدهٔ عربی', 'BR' => 'برزیل', 'NL' => 'هلند', 'ES' => 'اسپانیا', 'IT' => 'ایتالیا',
		'AT' => 'اتریش', 'BE' => 'بلژیک', 'PT' => 'پرتغال', 'FI' => 'فنلاند', 'GR' => 'یونان',
		'IE' => 'ایرلند', 'NO' => 'نروژ', 'DK' => 'دانمارک', 'CH' => 'سوئیس', 'SA' => 'عربستان سعودی',
		'QA' => 'قطر', 'KW' => 'کویت', 'BH' => 'بحرین', 'OM' => 'عمان', 'IQ' => 'عراق',
		'AF' => 'افغانستان', 'PK' => 'پاکستان', 'IN' => 'هند', 'LB' => 'لبنان', 'JO' => 'اردن',
		'EG' => 'مصر', 'ZA' => 'آفریقای جنوبی', 'AR' => 'آرژانتین', 'MX' => 'مکزیک', 'JP' => 'ژاپن',
		'KR' => 'کرهٔ جنوبی', 'CN' => 'چین', 'SG' => 'سنگاپور', 'MY' => 'مالزی', 'ID' => 'اندونزی',
		'TH' => 'تایلند',
	);
}

/** Full deadline sentence in the Teacher's selected timezone and calendar. */
function dzn_theme_platform_teacher_deadline_sentence( $utc, $timezone, $calendar, $locale = '' ) {
	$date = dzn_theme_platform_calendar_time( (string) $utc, $timezone, $calendar, $locale, 'date' );
	$time = dzn_theme_platform_calendar_time( (string) $utc, $timezone, $calendar, $locale, 'time' );
	if ( '' === $date || '' === $time ) { return ''; }
	return 'تا ' . $date . '، ساعت ' . $time . ' فرصت دارید به این درخواست پاسخ دهید.';
}

/**
 * Canonical lesson temporal state from UTC instants only.
 *
 * Boundary rules: now < start is upcoming; start <= now < end is in progress;
 * now >= end is ended. A missing or invalid end makes the state unknown rather
 * than letting the presentation guess. This function grants no capability.
 *
 * @return string upcoming|in_progress|ended|unknown
 */
function dzn_theme_platform_lesson_temporal_state( array $lesson, $now = null ) {
	$now = null === $now ? time() : (int) $now;
	$start = dzn_theme_platform_utc_timestamp( $lesson['starts_at_utc'] ?? '' );
	$end = dzn_theme_platform_utc_timestamp( $lesson['ends_at_utc'] ?? '' );
	if ( ! $start ) { return 'unknown'; }
	if ( $now < $start ) { return 'upcoming'; }
	if ( ! $end ) { return 'unknown'; }
	return $now < $end ? 'in_progress' : 'ended';
}

function dzn_theme_platform_booking_join_message( array $booking, $within_window ) {
	if ( ! $within_window ) { return 'ورود به کلاس از ۳۰ دقیقه پیش از شروع تا ۳۰ دقیقه پس از پایان فعال است.'; }
	if ( 'provider_conference_unavailable' === ( $booking['join_issue'] ?? '' ) ) { return 'Google Calendar ساخته شده، اما پیوند Meet هنوز آماده نیست. لطفاً با پشتیبانی دلنوازان تماس بگیرید.'; }
	$readiness = dzn_theme_platform_meet_readiness( $booking, true );
	if ( 'ready' === (string) ( $readiness['state'] ?? '' ) ) { return ''; }
	return dzn_theme_platform_meet_readiness_message( (string) ( $readiness['state'] ?? 'unavailable' ), (string) ( $readiness['reason'] ?? '' ) );
}

/**
 * Participant classroom join window shared by Teacher and Student presentation.
 *
 * The window opens 30 minutes before the start and closes 30 minutes after the
 * end. It mirrors Platform\Portals\ParticipantJoinWindow so a visible button
 * and the server-side gate can never disagree when the Platform is loaded.
 */
function dzn_theme_platform_within_join_window( $start, $end, $now = null ) {
	$start = (int) $start;
	$end = (int) $end;
	if ( ! $start || ! $end ) { return false; }
	$now = null === $now ? time() : (int) $now;
	$class = '\\Delnavazan\\Platform\\Portals\\ParticipantJoinWindow';
	if ( class_exists( $class ) ) { return (bool) $class::contains( $start, $end, $now ); }
	return $now >= $start - 1800 && $now <= $end + 1800;
}

function dzn_theme_platform_lesson_state( array $lesson, $now = null ) {
	$now = null === $now ? time() : (int) $now;
	$temporal = dzn_theme_platform_lesson_temporal_state( $lesson, $now );
	if ( 'in_progress' === $temporal ) { return 'in_progress'; }
	if ( 'ended' === $temporal ) { return 'ended'; }
	if ( 'unknown' === $temporal ) { return '' === trim( (string) ( $lesson['starts_at_utc'] ?? '' ) ) ? 'none' : 'unknown'; }
	$start = dzn_theme_platform_utc_timestamp( $lesson['starts_at_utc'] ?? '' );
	return $start && $start - $now <= HOUR_IN_SECONDS ? 'starting_soon' : 'upcoming';
}

function dzn_theme_platform_history_item( array $lesson, $calendar = 'gregorian', $locale = '', $timezone = '' ) {
	$outcome = (string) ( $lesson['delivery_state_summary'] ?? 'not_recorded' );
	$attendance = (string) ( $lesson['attendance_state_summary'] ?? 'not_recorded' );
	$labels = array(
		'completed' => 'برگزار شد',
		'delivered' => 'برگزار شد',
		'presumed_completed' => 'پایان زمان‌بندی‌شده؛ حضور تأیید نشده',
		'not_recorded' => 'وضعیت برگزاری ثبت نشده',
		'cancelled' => 'لغو شده',
	);
	$attendance_labels = array(
		'settled' => 'حضور و برگزاری تأیید شد',
		'adjudicated' => 'وضعیت حضور داوری و نهایی شد',
		'closed_no_change' => 'بررسی حضور بدون تغییر بسته شد',
		'settlement_pending' => 'در انتظار نهایی‌شدن وضعیت حضور',
		'ready_for_review' => 'وضعیت حضور در انتظار بررسی',
		'open' => 'پروندهٔ حضور باز است',
	);
	// History is read by the Student, so the row's date must be the Student's wall clock. The
	// schedule zone (usually the Teacher's) is only a fallback when the caller has no zone.
	$timezone = trim( (string) $timezone ) ?: ( (string) ( $lesson['schedule_timezone'] ?? '' ) ?: ( wp_timezone_string() ?: 'UTC' ) );
	$end = dzn_theme_platform_utc_timestamp( $lesson['ends_at_utc'] ?? '' );
	$canonical = ! str_contains( (string) ( $lesson['version'] ?? '' ), 'booking_class' )
		&& in_array( (string) ( $lesson['lifecycle_state'] ?? '' ), array( 'authorised', 'completed' ), true )
		&& ! empty( $lesson['enrolment_uid'] )
		&& ! str_starts_with( (string) ( $lesson['schedule_version_uid'] ?? '' ), 'legacy-' );
	$absence_reported = ! empty( $lesson['absence_reported'] );
	$replacement_recorded = ! empty( $lesson['replacement_lesson_uid'] );
	$outcome_label = $labels[ $outcome ] ?? $outcome;
	$outcome_tone = in_array( $outcome, array( 'completed', 'delivered' ), true ) ? 'success' : 'muted';
	// A completion/attendance summary is evidence; the row's date is not. When a delivery
	// outcome is not yet recorded, surface the canonical attendance state instead of
	// presenting an ended-by-clock class as if it had been held.
	if ( ! in_array( $outcome, array( 'completed', 'delivered', 'presumed_completed', 'cancelled' ), true ) && isset( $attendance_labels[ $attendance ] ) ) {
		$outcome_label = $attendance_labels[ $attendance ];
		$outcome_tone = in_array( $attendance, array( 'settled', 'adjudicated', 'closed_no_change' ), true ) ? 'success' : 'warning';
	}
	if ( $absence_reported ) {
		if ( 'student_disputes_class' === (string) ( $lesson['absence_reason'] ?? '' ) ) {
			$outcome_label = 'اعتراض هنرجو ثبت شده است';
		} elseif ( $replacement_recorded ) {
			$outcome_label = 'غیبت اعلام‌شده — جلسهٔ جبرانی ثبت شد';
		} elseif ( 'cancelled' === (string) ( $lesson['lifecycle_state'] ?? '' ) ) {
			$outcome_label = 'غیبت اعلام‌شده — کلاس لغو شده';
		} elseif ( empty( $lesson['absence_allocated'] ) ) {
			$outcome_label = 'غیبت اعلام‌شده — ظرفیت جبرانی ترم تکمیل است';
		} else {
			$outcome_label = 'غیبت اعلام‌شده توسط هنرجو';
		}
		$outcome_tone = $replacement_recorded ? 'success' : 'warning';
	}
	return array(
		'date' => dzn_theme_platform_calendar_time( $lesson['starts_at_utc'] ?? '', $timezone, $calendar, $locale, 'date' ),
		'starts_at_utc' => (string) ( $lesson['starts_at_utc'] ?? '' ),
		'starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $lesson['starts_at_utc'] ?? '' ) ),
		'title' => (string) ( $lesson['instrument_name'] ?? '' ) !== '' ? (string) $lesson['instrument_name'] : ( (string) ( $lesson['course_name'] ?? '' ) !== '' ? (string) $lesson['course_name'] : (string) ( $lesson['course_reference'] ?? '' ) ),
		'outcome' => $outcome_label,
		'tone' => $outcome_tone,
		'delivery_state' => $outcome,
		'attendance_state' => $attendance,
		'detail' => '',
		'report_issue_available' => $canonical && $end && $end <= time(),
		'report_issue_action_url' => admin_url( 'admin-post.php?action=dzn_student_report_lesson_issue' ),
		'report_issue_nonce' => wp_create_nonce( 'dzn_student_report_lesson_issue' ),
		'lesson_uid' => (string) ( $lesson['lesson_uid'] ?? '' ),
		'schedule_version_uid' => (string) ( $lesson['schedule_version_uid'] ?? '' ),
	);
}

/**
 * Student Portal navigation, available for every presentation state.
 *
 * Schedule and payments are only added after their authorised projections have
 * been read for this request. The maximum is four items so the mobile tab bar
 * never carries a decorative empty destination.
 *
 * @param string $screen            home|account|schedule|payments.
 * @param bool   $include_schedule  The lesson read returned authorised rows.
 * @param bool   $include_payments  The commercial read returned obligations.
 * @return array
 */
function dzn_theme_platform_student_navigation( $screen, $include_schedule = false, $include_payments = false ) {
	$base_url = home_url( '/student-portal/' );
	$items = array(
		array( 'label' => 'کلاس‌ها', 'url' => $base_url, 'current' => in_array( $screen, array( 'home', 'schedule' ), true ) ),
	);
	if ( $include_payments ) {
		$items[] = array( 'label' => 'پرداخت', 'url' => add_query_arg( 'portal-view', 'payments', $base_url ), 'current' => 'payments' === $screen );
	}
	$items[] = array( 'label' => 'حساب کاربری', 'url' => add_query_arg( 'portal-view', 'account', $base_url ), 'current' => 'account' === $screen );
	return array_slice( $items, 0, 4 );
}

/**
 * A Portal model for a state that carries no student data.
 *
 * Used when the session is authenticated but not linked to a student principal,
 * when the Platform read fails, or when the student has no enrolled data yet.
 * The Theme must never present one of these as an empty-but-working portal.
 *
 * @param string $screen home|account.
 * @param string $state  not_linked|error|no_data.
 * @return array
 */
function dzn_theme_platform_portal_read_reason( $reason = null ): string {
	static $current = '';
	if ( null !== $reason ) { $current = (string) $reason; }
	return $current;
}

function dzn_theme_platform_student_state_model( $screen, $state ) {
	return array(
		'available'  => false,
		'state'      => $state,
		'reason'     => dzn_theme_platform_portal_read_reason(),
		'screen'     => $screen,
		'source'     => 'platform',
		'student'    => array(),
		'navigation' => dzn_theme_platform_student_navigation( $screen ),
	);
}

/**
 * Resolve the current session's canonical student read.
 *
 * Distinguishes "this session is not linked to a student" from "the read failed"
 * so the portal can tell the learner the truth instead of showing one generic
 * not-ready message. Only the declared principal-resolution refusals count as
 * not-linked; anything else is an error.
 *
 * @return array{state:string,data?:array,reason?:string}
 */
function dzn_theme_platform_student_read() {
	// Anonymous access is its own state: it must never be reported as an
	// unlinked-but-authenticated learner.
	dzn_theme_platform_portal_read_reason( is_user_logged_in() ? '' : 'portal_principal_required' );
	if ( ! is_user_logged_in() ) { return array( 'state' => 'signed_out', 'reason' => 'portal_principal_required' ); }
	$service = dzn_theme_platform_portal_service();
	if ( ! $service ) { dzn_theme_platform_portal_read_reason( 'platform_unavailable' ); return array( 'state' => 'error', 'reason' => 'platform_unavailable' ); }
	try {
		$data = $service->student();
		dzn_theme_platform_portal_read_reason( '' );
		return array( 'state' => 'ok', 'data' => $data );
	} catch ( Throwable $e ) {
		$reason = (string) $e->getMessage();
		$signed_out = array( 'portal_principal_required' );
		$unlinked = array( 'portal_principal_unresolved', 'portal_principal_ambiguous', 'portal_principal_kind_not_permitted' );
		$state = in_array( $reason, $signed_out, true )
			? 'signed_out'
			: ( in_array( $reason, $unlinked, true ) ? 'not_linked' : 'error' );
		// Inside a Support View the administrator needs the throw site, not only the
		// vocabulary code, to tell an ownership refusal from a data-integrity refusal.
		if ( function_exists( 'dzn_theme_support_view_context' ) && null !== dzn_theme_support_view_context() ) {
			$reason .= ' @ ' . basename( (string) $e->getFile() ) . ':' . (int) $e->getLine();
		}
		dzn_theme_platform_portal_read_reason( $reason );
		return array(
			'state'  => $state,
			'reason' => $reason,
		);
	}
}

/**
 * Decide the portal state for a successful, canonical student read.
 *
 * An account with no enrolments, lessons, or pending booking requests has nothing canonical to show
 * yet, so the portal says so rather than rendering an empty shell.
 *
 * An enrolment with zero lessons is deliberately a **different** case and stays
 * a working portal: a newly enrolled learner may legitimately have no lesson
 * scheduled yet, and the schedule arrives later from the Platform. Only the
 * absence of all three collections is a not-yet-enrolled state.
 *
 * @param array $lessons    Canonical lesson read models.
 * @param array $enrolments Canonical enrolment read models.
 * @return string ok|no_data
 */
function dzn_theme_platform_student_portal_state( array $lessons, array $enrolments, array $booking_requests = array(), array $booking_classes = array(), array $post_intro = array() ) {
	if ( ! $lessons && ! $enrolments && ! $booking_requests && ! $booking_classes && ! $post_intro ) {
		return 'no_data';
	}

	return 'ok';
}

/**
 * Build term progress only when the selected enrolment has a real term identity.
 * Lesson rows must match both the enrolment and that term; an unknown term is
 * not presented as a current-term total.
 */
function dzn_theme_platform_student_term_progress( $enrolment, $next, array $lessons, array $payments = array() ) {
	if ( ! is_array( $enrolment ) ) { return array(); }
	$enrolment_uid = (string) ( $enrolment['enrolment_uid'] ?? '' );
	if ( '' === $enrolment_uid ) { return array(); }
	$term_reference = trim( (string) ( $enrolment['term_reference'] ?? '' ) );
	$next_enrolment_uid = is_array( $next ) ? (string) ( $next['enrolment_uid'] ?? '' ) : '';
	$next_term_reference = is_array( $next ) ? trim( (string) ( $next['term_reference'] ?? '' ) ) : '';
	if ( '' !== $next_term_reference && $next_enrolment_uid === $enrolment_uid ) {
		if ( '' !== $term_reference && $term_reference !== $next_term_reference ) { return array(); }
		$term_reference = $next_term_reference;
	}
	if ( '' === $term_reference ) { return array(); }
	$related = array_values( array_filter( $lessons, static function ( $row ) use ( $enrolment_uid, $term_reference ) {
		return (string) ( $row['enrolment_uid'] ?? '' ) === $enrolment_uid
			&& (string) ( $row['term_reference'] ?? '' ) === $term_reference
			// A replacement Lesson is its own entitlement, never a thirteenth scheduled
			// session in the Term total.
			&& 'replacement' !== (string) ( $row['lesson_kind'] ?? '' );
	} ) );
	$completed = count( array_filter( $related, static function ( $row ) {
		return in_array( $row['delivery_state_summary'] ?? '', array( 'completed', 'delivered' ), true );
	} ) );
	// Cancellation is a separate lifecycle fact. It stays inside the scheduled Term total
	// and is removed from the remaining count only through the canonical cancelled state.
	$cancelled = count( array_filter( $related, static function ( $row ) {
		return 'cancelled' === (string) ( $row['lifecycle_state'] ?? '' )
			|| 'cancelled' === (string) ( $row['delivery_state_summary'] ?? '' );
	} ) );
	$recorded = count( $related );
	// A Term is a fixed twelve-session class. Keep the timeline at that full
	// length from the first recorded class so the Student always sees the
	// remaining path, never a two- or three-segment partial line.
	$term_sessions = 12;
	if ( class_exists( '\Delnavazan\Platform\Core\Application\CanonicalTermAuthorityService' ) ) {
		$term_sessions = (int) \Delnavazan\Platform\Core\Application\CanonicalTermAuthorityService::SESSION_ALLOCATION;
	}
	$term_sessions = max( 1, $term_sessions );
	$completed = min( $completed, $term_sessions );
	$remaining = max( 0, $term_sessions - $completed - $cancelled );
	$funded_sessions = 0;
	$obligations = is_array( $payments['obligations'] ?? null ) ? $payments['obligations'] : array();
	if ( 'ok' === (string) ( $payments['state'] ?? '' ) && $obligations ) {
		foreach ( $obligations as $obligation ) {
			if ( ! is_array( $obligation ) ) { continue; }
			$from = (int) ( $obligation['sessions_from'] ?? 0 );
			$to = (int) ( $obligation['sessions_to'] ?? 0 );
			$state = (string) ( $obligation['payment_state'] ?? '' );
			if ( $from > 0 && $to >= $from && $funded_sessions === $from - 1
				&& in_array( $state, array( 'paid', 'paid_prerequisite_pending' ), true ) ) {
				$funded_sessions = min( $term_sessions, $to );
			}
		}
	}
	// When the commercial read is unavailable, canonical issued Lessons still provide a
	// conservative lower bound for the funded tranche; never infer additional unpaid Lessons.
	if ( $funded_sessions < 1 && $recorded > 0 ) { $funded_sessions = min( $term_sessions, $recorded ); }
	$funded_remaining = $funded_sessions > 0 ? max( 0, $funded_sessions - $completed - $cancelled ) : 0;
	$unpaid_sessions = $funded_sessions > 0 ? max( 0, $term_sessions - $funded_sessions ) : 0;
	$instrument = trim( (string) ( $enrolment['instrument_name'] ?? '' ) );
	if ( '' === $instrument ) { $instrument = trim( (string) ( $enrolment['course_name'] ?? '' ) ); }
	$replacement_allowance = max( 0, (int) ( $enrolment['replacement_allowance'] ?? 0 ) );
	$replacement_used = max( 0, (int) ( $enrolment['replacement_used'] ?? 0 ) );
	$replacement_pending_allocated = max( 0, (int) ( $enrolment['replacement_pending_allocated'] ?? 0 ) );
	$replacement_available = max( 0, (int) ( $enrolment['replacement_available'] ?? $enrolment['replacement_remaining'] ?? 0 ) );
	$replacement_remaining = max( 0, (int) ( $enrolment['replacement_remaining'] ?? $replacement_available ) );
	// A reported absence is unresolved until a replacement Lesson exists for that origin. The
	// allocation service decides which occurrences own a slot; anything beyond it is an excess
	// report the Student must not be told is a schedulable replacement.
	$unresolved_absences = count( array_filter( $related, static function ( $row ) {
		return ! empty( $row['absence_reported'] )
			&& empty( $row['absence_resolved'] )
			&& 'cancelled' !== (string) ( $row['lifecycle_state'] ?? '' )
			&& (string) ( $row['absence_reason'] ?? '' ) !== 'student_disputes_class'
			&& (string) ( $row['lesson_kind'] ?? '' ) !== 'replacement'
			&& (string) ( $row['replacement_lesson_uid'] ?? '' ) === '';
	} ) );
	$replacement_shortfall = max( 0, $unresolved_absences - $replacement_pending_allocated );
	$replacement_limit_message = '';
	if ( $replacement_shortfall > 0 ) {
		$replacement_limit_message = sprintf( 'برای %d جلسهٔ غیبت‌شده ظرفیت جلسهٔ جبرانی این ترم باقی نمانده است. این مورد برای بررسی مدیر ثبت شده است.', $replacement_shortfall );
	}
	$fa = static fn( int $value ): string => dzn_theme_platform_persian_digits( (string) max( 0, $value ) );
	return array(
		'title' => '' !== $instrument ? 'ترم جاری · ' . $instrument : 'ترم جاری',
		'completed' => $completed,
		'cancelled' => $cancelled,
		'remaining' => $remaining,
		'total' => $term_sessions,
		'recorded' => $recorded,
		'current_label' => $recorded ? sprintf( 'جلسهٔ %d از %d', min( $term_sessions, $completed + 1 ), $term_sessions ) : '',
		'progress_label' => 'پیشرفت دوره',
		'completed_label' => sprintf( '%s از %s جلسه', $fa( $completed ), $fa( $term_sessions ) ),
		'remaining_label' => sprintf( '%s جلسه باقی‌مانده در کل ترم', $fa( $remaining ) ),
		'funded_label' => $funded_sessions > 0 ? sprintf( '%s جلسهٔ پرداخت‌شدهٔ باقی‌مانده', $fa( $funded_remaining ) ) : '',
		'unpaid_label' => $unpaid_sessions > 0 ? sprintf( '%s جلسه پس از پرداخت قسط بعدی', $fa( $unpaid_sessions ) ) : '',
		'funded_sessions' => $funded_sessions,
		'unpaid_sessions' => $unpaid_sessions,
		'cancelled_label' => $cancelled > 0 ? sprintf( '%s جلسه لغو شده', $fa( $cancelled ) ) : '',
		'replacement_label' => sprintf( 'جبرانی: %s از %s باقی‌مانده', $fa( $replacement_available ), $fa( $replacement_allowance ) ),
		'replacement_allowance' => $replacement_allowance,
		'replacement_used' => $replacement_used,
		'replacement_pending_allocated' => $replacement_pending_allocated,
		'replacement_allocated_total' => $replacement_used + $replacement_pending_allocated,
		'replacement_available' => $replacement_available,
		'replacement_remaining' => $replacement_remaining,
		'replacement_lessons' => is_array( $enrolment['replacement_lessons'] ?? null ) ? $enrolment['replacement_lessons'] : array(),
		'replacement_unresolved_absences' => $unresolved_absences,
		'replacement_shortfall' => $replacement_shortfall,
		'replacement_limit_message' => $replacement_limit_message,
	);
}

/** Presentation of the Student's Term replacement allowance and replacement class states. */
function dzn_theme_platform_student_replacement_summary( array $term, $timezone, $calendar = 'gregorian', $locale = '' ) {
	$allowance = max( 0, (int) ( $term['replacement_allowance'] ?? 0 ) );
	$used = max( 0, (int) ( $term['replacement_used'] ?? 0 ) );
	$pending = max( 0, (int) ( $term['replacement_pending_allocated'] ?? 0 ) );
	$available = max( 0, (int) ( $term['replacement_available'] ?? $term['replacement_remaining'] ?? 0 ) );
	if ( $allowance < 1 ) {
		return array( 'normal_replacement' => '', 'replacement_items' => array() );
	}
	$items = array();
	foreach ( (array) ( $term['replacement_lessons'] ?? array() ) as $row ) {
		if ( ! is_array( $row ) ) { continue; }
		$scheduled = ! empty( $row['starts_at_utc'] ) && '' !== (string) ( $row['schedule_version_uid'] ?? '' );
		$lifecycle = (string) ( $row['lifecycle_state'] ?? '' );
		$status = 'cancelled' === $lifecycle ? 'لغو شده' : ( $scheduled ? 'زمان تأییدشده' : 'در انتظار تعیین زمان' );
		$items[] = array(
			'when' => $scheduled ? dzn_theme_platform_calendar_time( (string) $row['starts_at_utc'], $timezone, $calendar, $locale, 'datetime' ) : '',
			'status' => $status,
			'confirmed' => $scheduled && 'cancelled' !== $lifecycle,
		);
	}
	return array(
		'normal_replacement' => sprintf( 'جایگزین‌های ترم: %d از %d استفاده شده · %d در انتظار · %d قابل استفاده', $used, $allowance, $pending, $available ),
		'replacement_items' => $items,
	);
}

/** The next class that belongs to one Enrolment, never another class's Lesson or an intro booking. */
function dzn_theme_platform_student_next_class_label( array $enrolment, array $lessons, $timezone, $calendar = 'gregorian', $locale = '', $now = null ) {
	$now = null === $now ? time() : (int) $now;
	$enrolment_uid = (string) ( $enrolment['enrolment_uid'] ?? '' );
	if ( '' === $enrolment_uid ) { return 'کلاس آینده‌ای ثبت نشده است'; }
	$rank = static function ( array $row ) use ( $now ) {
		$order = array( 'in_progress' => 0, 'upcoming' => 1, 'unknown' => 2 );
		return $order[ dzn_theme_platform_lesson_temporal_state( $row, $now ) ] ?? 9;
	};
	$candidate = null;
	foreach ( $lessons as $row ) {
		if ( ! is_array( $row ) || (string) ( $row['enrolment_uid'] ?? '' ) !== $enrolment_uid ) { continue; }
		$state = dzn_theme_platform_lesson_temporal_state( $row, $now );
		if ( ! in_array( $state, array( 'in_progress', 'upcoming', 'unknown' ), true ) ) { continue; }
		if ( ! $candidate ) { $candidate = $row; continue; }
		$row_rank = $rank( $row );
		$candidate_rank = $rank( $candidate );
		if ( $row_rank < $candidate_rank || ( $row_rank === $candidate_rank && strcmp( (string) ( $row['starts_at_utc'] ?? '' ), (string) ( $candidate['starts_at_utc'] ?? '' ) ) < 0 ) ) {
			$candidate = $row;
		}
	}
	if ( ! $candidate ) { return 'کلاس آینده‌ای ثبت نشده است'; }
	return 'کلاس بعدی: ' . dzn_theme_platform_calendar_time( (string) $candidate['starts_at_utc'], $timezone, $calendar, $locale, 'month_day' );
}

/**
 * Build one Term timeline per active class (Enrolment).
 *
 * A Student may hold several simultaneous classes. Each class owns its own
 * twelve-session Term, progress and replacement allowance, so the portal must
 * never let one Enrolment's lessons or allowance stand in for another's.
 */
function dzn_theme_platform_student_term_models( array $enrolments, array $lessons, $next, $timezone, $calendar = 'gregorian', $locale = '', $now = null, array $payments = array() ) {
	$now = null === $now ? time() : (int) $now;
	$next_enrolment_uid = is_array( $next ) ? (string) ( $next['enrolment_uid'] ?? '' ) : '';
	$lead = array();
	$others = array();
	foreach ( $enrolments as $candidate ) {
		if ( ! is_array( $candidate ) || ! in_array( (string) ( $candidate['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ) { continue; }
		if ( '' !== $next_enrolment_uid && (string) ( $candidate['enrolment_uid'] ?? '' ) === $next_enrolment_uid ) {
			$lead[] = $candidate;
		} else {
			$others[] = $candidate;
		}
	}
	$models = array();
	foreach ( array_merge( $lead, $others ) as $enrolment ) {
		$progress = dzn_theme_platform_student_term_progress( $enrolment, $next, $lessons, $payments );
		if ( ! $progress ) { continue; }
		$replacement_summary = dzn_theme_platform_student_replacement_summary( $progress, $timezone, $calendar, $locale );
		$models[] = array_merge(
			$progress,
			array(
				'next_label' => dzn_theme_platform_student_next_class_label( $enrolment, $lessons, $timezone, $calendar, $locale, $now ),
				'normal_replacement' => (string) ( $replacement_summary['normal_replacement'] ?? '' ),
				'replacement_items' => (array) ( $replacement_summary['replacement_items'] ?? array() ),
				'academy_owed_remedial' => '',
				'academy_owed_tone' => 'muted',
			)
		);
	}
	return $models;
}

/** The handful of academy service-area timezones used for local scheduling. */
function dzn_theme_platform_service_timezone_options() {
	$out = array();
	if ( class_exists( '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourRule' ) ) {
		try {
			foreach ( \Delnavazan\Platform\Core\Application\Finance\GoldenHourRule::defaults() as $key => $area ) {
				$timezone = (string) ( $area['timezone'] ?? '' );
				if ( '' !== $timezone ) { $out[ $timezone ] = (string) ( $area['label'] ?? $key ) . ' — ' . $timezone; }
			}
		} catch ( Throwable ) { $out = array(); }
	}
	if ( ! $out ) {
		$out = array( 'Australia/Brisbane' => 'Australia — Australia/Brisbane', 'Asia/Tehran' => 'Iran — Asia/Tehran', 'UTC' => 'UTC' );
	}
	return $out;
}

/** Build a signed calendar download URL only from an already authorised portal row. */
function dzn_theme_platform_calendar_export_url( $role, array $row ) {
	$class = '\\Delnavazan\\Platform\\Portals\\PortalCalendarExportService';
	$is_booking = str_contains( (string) ( $row['version'] ?? '' ), '_booking_class_v1' );
	$source = $is_booking ? 'booking' : 'lesson';
	$event_id = (string) ( $row[ $is_booking ? 'confirmation_uid' : 'lesson_uid' ] ?? '' );
	if ( ! class_exists( $class ) || '' === $event_id ) { return ''; }
	try {
		$action = $class::nonceAction( (string) $role, $source, $event_id );
		return add_query_arg(
			array(
				'action' => 'dzn_portal_calendar_export',
				'role' => (string) $role,
				'source' => $source,
				'event' => $event_id,
				'_wpnonce' => wp_create_nonce( $action ),
			),
			admin_url( 'admin-post.php' )
		);
	} catch ( Throwable ) { return ''; }
}

/** Central Google Meet classroom readiness. The theme never queries principals or provider storage. */
function dzn_theme_platform_meet_classroom_ready( array $row, $is_booking ) {
	$class = '\\Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\MeetClassroomJoinService';
	if ( ! class_exists( $class ) ) { return false; }
	try { return ( new $class() )->readyForRow( $row, (bool) $is_booking ); }
	catch ( Throwable $e ) { return false; }
}

/** Secret-free readiness state used to explain an unavailable join action. */
function dzn_theme_platform_meet_readiness( array $row, $is_booking ) {
	$class = '\\Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\MeetClassroomJoinService';
	if ( ! class_exists( $class ) ) { return array( 'state' => 'unavailable', 'reason' => 'service_unavailable' ); }
	try {
		$result = ( new $class() )->readinessForRow( $row, (bool) $is_booking );
		return is_array( $result ) ? $result : array( 'state' => 'unavailable', 'reason' => 'unknown' );
	} catch ( Throwable $e ) {
		return array( 'state' => 'unavailable', 'reason' => 'unavailable' );
	}
}

/** Concise localized recovery copy for a non-ready classroom. */
function dzn_theme_platform_meet_readiness_message( $state, $reason = '' ) {
	$messages = array(
		'missing'      => 'کلاس Google Meet هنوز ساخته نشده است. تیم پشتیبانی دلنوازان در حال آماده‌سازی آن است.',
		'provisioning' => 'کلاس Google Meet در حال آماده‌سازی است؛ لطفاً چند دقیقه دیگر صفحه را تازه کنید.',
		'blocked'      => 'دسترسی هم‌میزبان کلاس تأیید نشده است؛ برای رفع آن با پشتیبانی دلنوازان تماس بگیرید.',
		'failed'       => 'ساخت کلاس Google Meet کامل نشد؛ برای بررسی و تلاش دوباره با پشتیبانی دلنوازان تماس بگیرید.',
		'cancelled'    => 'این کلاس لغو شده است و ورود به آن امکان‌پذیر نیست.',
		'completed'    => 'این کلاس به پایان رسیده است.',
		'unavailable'  => 'دسترسی ورود برای این جلسه تأیید نشده است. صفحه را تازه کنید یا با پشتیبانی دلنوازان تماس بگیرید.',
		'invalid'      => 'اطلاعات این جلسه معتبر نیست؛ لطفاً با پشتیبانی دلنوازان تماس بگیرید.',
	);
	if ( 'unavailable' === $state && 'reference_missing' === $reason ) {
		return 'پیوند امن Google Meet در دسترس نیست؛ با پشتیبانی دلنوازان تماس بگیرید.';
	}
	if ( 'unavailable' === $state && 'booking_not_confirmed' === $reason ) {
		return 'این کلاس آشنایی هنوز تأیید نشده است؛ پس از تأیید، ورود فعال می‌شود.';
	}
	return $messages[ $state ] ?? 'دسترسی ورود برای این جلسه تأیید نشده است.';
}

/** Availability of the centralized Google Meet classroom. */
function dzn_theme_platform_livekit_available( $role, array $row, $is_booking, $within_join ) {
	if ( ! $within_join ) { return false; }
	if ( $is_booking ) {
		return in_array( (string) ( $row['version'] ?? '' ), array( 'student_booking_class_v1', 'teacher_booking_class_v1' ), true )
			&& 'confirmed' === (string) ( $row['confirmation_state'] ?? 'confirmed' )
			&& dzn_theme_platform_meet_classroom_ready( $row, true );
	}
	return 'authorised' === (string) ( $row['lifecycle_state'] ?? '' ) && dzn_theme_platform_meet_classroom_ready( $row, false );
}

/** The Meet link remains an explicit, server-opened action with its own provider check. */
function dzn_theme_platform_meet_available( array $row, $is_booking, $within_join ) {
	if ( ! $within_join ) { return false; }
	if ( $is_booking ) {
		return in_array( (string) ( $row['version'] ?? '' ), array( 'student_booking_class_v1', 'teacher_booking_class_v1' ), true )
			&& 'confirmed' === (string) ( $row['confirmation_state'] ?? 'confirmed' )
			&& dzn_theme_platform_meet_classroom_ready( $row, true );
	}
	return 'authorised' === (string) ( $row['lifecycle_state'] ?? '' ) && dzn_theme_platform_meet_classroom_ready( $row, false );
}

function dzn_theme_platform_livekit_action_url( $role ) {
	return admin_url( 'admin-post.php?action=' . ( 'teacher' === $role ? 'dzn_teacher_join_class' : 'dzn_student_join_class' ) );
}

function dzn_theme_platform_livekit_nonce( $role ) {
	return wp_create_nonce( ( 'teacher' === $role ? 'dzn_teacher_join_class' : 'dzn_student_join_class' ) );
}

function dzn_theme_platform_livekit_message( array $row, $is_booking, $within_join, $livekit_available, $meet_available ) {
	if ( 'cancelled' === (string) ( $row['lifecycle_state'] ?? '' ) ) { return 'این کلاس لغو شده است و ورود به آن امکان‌پذیر نیست.'; }
	if ( 'completed' === (string) ( $row['lifecycle_state'] ?? '' ) ) { return 'این کلاس به پایان رسیده است.'; }
	if ( ! $within_join ) { return 'ورود به کلاس از ۳۰ دقیقه پیش از شروع تا ۳۰ دقیقه پس از پایان فعال است.'; }
	if ( $livekit_available || $meet_available ) { return ''; }
	$readiness = dzn_theme_platform_meet_readiness( $row, $is_booking );
	return dzn_theme_platform_meet_readiness_message( (string) ( $readiness['state'] ?? 'unavailable' ), (string) ( $readiness['reason'] ?? '' ) );
}

/**
 * A truthful provisioning notice for an Enrolment whose Term/Lessons are not ready yet.
 *
 * The payment-received wording is impossible without `payment_verified`; a redirect return or the
 * mere existence of an Enrolment is never payment evidence.
 *
 * @param array<int,array> $enrolments Student Portal Enrolment projections.
 * @return array{state:string,message_code:string,title:string,message:string,course_reference:string}|array
 */
function dzn_theme_platform_provisioning_notice( array $enrolments ) {
	$messages = array(
		'enrolment_awaiting_payment_confirmation' => array( 'ثبت‌نام شما ثبت شد', 'برای فعال‌شدن کلاس‌ها، پرداخت این ترم را از بخش پرداخت‌ها تکمیل کنید. پس از تأیید پرداخت، برنامهٔ کلاسی در همین صفحه آماده می‌شود.' ),
		'payment_received_classes_preparing' => array( 'پرداخت دریافت شد', 'پرداخت شما تأیید شد و کلاس‌های شما در حال آماده‌سازی است. برنامهٔ کلاسی پس از تکمیل در همین صفحه نمایش داده می‌شود.' ),
		'next_instalment_due' => array( 'قسط اول ثبت شد', 'شش جلسهٔ نخست فعال شد. برای فعال‌شدن جلسات ۷ تا ۱۲، قسط دوم را همین‌جا تکمیل کنید.' ),
		'schedule_review_required' => array( 'برنامهٔ کلاسی نیاز به بررسی دارد', 'ثبت‌نام شما محفوظ است. تیم پشتیبانی برای تکمیل برنامهٔ کلاسی با شما تماس می‌گیرد.' ),
		'enrolment_processing' => array( 'ثبت‌نام شما در حال پردازش است', 'اطلاعات ثبت‌نام شما دریافت شده است. وضعیت در همین صفحه به‌روز می‌شود.' ),
	);
	foreach ( $enrolments as $enrolment ) {
		if ( ! is_array( $enrolment ) ) { continue; }
		$state = (string) ( $enrolment['fulfilment_state'] ?? '' );
		if ( in_array( $state, array( '', 'completed', 'not_applicable' ), true ) ) { continue; }
		$code = (string) ( $enrolment['provisioning_message_code'] ?? '' );
		if ( 'payment_received_classes_preparing' === $code && empty( $enrolment['payment_verified'] ) ) { continue; }
		if ( ! isset( $messages[ $code ] ) ) { continue; }
		return array(
			'state' => $state,
			'message_code' => $code,
			'title' => $messages[ $code ][0],
			'message' => $messages[ $code ][1],
			'course_reference' => (string) ( $enrolment['course_reference'] ?? '' ),
			'course_name' => (string) ( $enrolment['course_name'] ?? '' ),
		);
	}
	return array();
}

/**
 * Read the owner-bound commercial obligations once per request.
 *
 * This is the existing Platform read; the Theme does not calculate amounts,
 * plans or eligibility. Any refusal or unknown shape becomes unavailable, and
 * the payments destination is not offered.
 *
 * @return array{state:string,obligations:array<int,array>}
 */
/**
 * Owner-bound payment history, independent of the online-checkout release flag.
 *
 * The Platform principal is the only identity key; a failed or unavailable read is reported as such.
 */
function dzn_theme_platform_student_payment_history_read() {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\Checkout\\StudentPaymentHistoryReadService';
	if ( ! class_exists( $class ) ) { return array( 'state' => 'unavailable', 'items' => array(), 'settled_minor' => 0, 'outstanding_minor' => 0, 'refunded_minor' => 0 ); }
	try {
		$resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
		$read = ( null !== $resolver ? new $class( $resolver ) : new $class() )->read();
		if ( ! is_array( $read ) || 'ok' !== ( $read['state'] ?? '' ) || ! is_array( $read['items'] ?? null ) ) { throw new RuntimeException( 'payment_history_unavailable' ); }
		return $read;
	} catch ( Throwable $error ) {
		return array( 'state' => 'unavailable', 'items' => array(), 'settled_minor' => 0, 'outstanding_minor' => 0, 'refunded_minor' => 0 );
	}
}

function dzn_theme_platform_student_commercial_read() {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\Checkout\\StudentCommercialCheckoutReadService';
	if ( ! class_exists( $class ) ) { return array( 'state' => 'unavailable', 'obligations' => array() ); }
	try {
		$resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
		$read = null !== $resolver
			? ( new $class( null, null, null, $resolver ) )->read()
			: ( new $class() )->read();
		if ( ! is_array( $read ) || 'ok' !== ( $read['state'] ?? '' ) || ! is_array( $read['obligations'] ?? null ) ) {
			return array( 'state' => 'unavailable', 'obligations' => array() );
		}
		$rows = array();
		foreach ( $read['obligations'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['obligation_uid'], $row['amount_minor'], $row['currency'], $row['payment_state'] ) ) { continue; }
			$rows[] = $row;
		}
		return array( 'state' => 'ok', 'obligations' => $rows );
	} catch ( Throwable $e ) {
		return array( 'state' => 'unavailable', 'obligations' => array() );
	}
}

/** One display-ready schedule row from an authorised lesson or booking class. */
function dzn_theme_platform_student_schedule_row( array $row, $is_booking, array $enrolments, $timezone, $now, $calendar = 'gregorian', $locale = '' ) {
	$start = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' );
	$end   = dzn_theme_platform_utc_timestamp( $row['ends_at_utc'] ?? '' );
	$temporal = dzn_theme_platform_lesson_temporal_state( $row, $now );
	$within_join = dzn_theme_platform_within_join_window( $start, $end, $now );
	$enrolment = array();
	if ( ! $is_booking ) {
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['enrolment_uid'] ?? '' ) === ( $row['enrolment_uid'] ?? '' ) ) { $enrolment = $candidate; break; }
		}
	}
	$course = trim( (string) ( $row['instrument_name'] ?? '' ) );
	if ( '' === $course ) { $course = trim( (string) ( $row['course_name'] ?? '' ) ); }
	if ( '' === $course ) { $course = (string) ( $row['course_reference'] ?? '' ); }
	$teacher = $is_booking
		? (string) ( $row['teacher_name'] ?? $row['teacher_display_reference'] ?? '' )
		: (string) ( $enrolment['teacher_name'] ?? $enrolment['assigned_teacher_display_reference'] ?? '' );
	$state = $is_booking
		? ( 'unknown' === $temporal ? 'unknown' : ( 'ended' === $temporal ? 'ended' : ( 'in_progress' === $temporal ? 'in_progress' : ( $within_join ? 'starting_soon' : 'upcoming' ) ) ) )
		: dzn_theme_platform_lesson_state( $row, $now );
	$livekit_available = dzn_theme_platform_livekit_available( 'student', $row, $is_booking, $within_join );
	$join_available = $livekit_available || dzn_theme_platform_meet_available( $row, $is_booking, $within_join );
	$livekit_message = dzn_theme_platform_livekit_message( $row, $is_booking, $within_join, $livekit_available, $join_available );
	// A Student may report an absence before the class or after a missed occurrence. The
	// Platform remains the authority on term state, cutover policy and finality; the Theme must
	// not hide the action only because the occurrence is no longer in the future.
	$absence_reported = ! $is_booking && ! empty( $row['absence_reported'] );
	$absence_resolved = ! $is_booking && ! empty( $row['absence_resolved'] );
	$absence_allocated = ! $is_booking && ! empty( $row['absence_allocated'] );
	$absence_excess = ! $is_booking && ! empty( $row['absence_excess'] );
	$replacement_lesson_uid = ! $is_booking ? (string) ( $row['replacement_lesson_uid'] ?? '' ) : '';
	$replacement_starts_at_utc = ! $is_booking ? (string) ( $row['replacement_starts_at_utc'] ?? '' ) : '';
	$absence_available = ! $is_booking
		&& in_array( (string) ( $row['lifecycle_state'] ?? '' ), array( 'authorised', 'completed' ), true )
		&& 'current' === (string) ( $enrolment['lifecycle_state'] ?? '' )
		&& 'settled' !== (string) ( $row['attendance_state_summary'] ?? '' )
		&& empty( $row['absence_final'] )
		&& ! $absence_reported
		&& ! $absence_resolved
		&& '' !== (string) ( $row['schedule_version_uid'] ?? '' );
	$absence_reason = ! $is_booking ? (string) ( $row['absence_reason'] ?? '' ) : '';
	$absence_label = '';
	if ( $absence_reported ) {
		if ( 'student_disputes_class' === $absence_reason ) {
			$absence_label = $absence_resolved ? 'اعتراض ثبت‌شده · بررسی‌شده' : 'اعتراض ثبت‌شده · در انتظار بررسی';
		} elseif ( '' !== $replacement_lesson_uid ) {
			$absence_label = 'غیبت اعلام‌شده · جلسهٔ جبرانی ثبت شد';
		} elseif ( $absence_resolved ) {
			$absence_label = 'غیبت اعلام‌شده · بررسی‌شده';
		} elseif ( $absence_excess ) {
			$absence_label = 'غیبت اعلام‌شده · ظرفیت جبرانی ترم تکمیل است · بررسی مدیر';
		} elseif ( 'cancelled' === (string) ( $row['lifecycle_state'] ?? '' ) ) {
			$absence_label = 'غیبت اعلام‌شده · کلاس لغو شده · بررسی آموزشگاه';
		} else {
			$absence_label = 'غیبت اعلام‌شده · در انتظار هماهنگی جلسهٔ جبرانی';
		}
	}
	$day_key = dzn_theme_platform_local_date_key( (string) ( $row['starts_at_utc'] ?? '' ), $timezone );
	$today_key = dzn_theme_platform_local_date_key( gmdate( 'Y-m-d H:i:s', $now ), $timezone );
	$delivery_state = $is_booking ? '' : (string) ( $row['delivery_state_summary'] ?? 'not_recorded' );
	$attendance_state = $is_booking ? '' : (string) ( $row['attendance_state_summary'] ?? 'not_recorded' );
	$history_labels = array(
		'completed' => array( 'برگزار شد', 'success' ),
		'delivered' => array( 'برگزار شد', 'success' ),
		'presumed_completed' => array( 'پایان زمان‌بندی‌شده؛ حضور تأیید نشده', 'warning' ),
		'cancelled' => array( 'لغو شده', 'muted' ),
		'not_recorded' => array( 'وضعیت برگزاری ثبت نشده', 'muted' ),
	);
	$attendance_labels = array(
		'settled' => array( 'حضور و برگزاری تأیید شد', 'success' ),
		'adjudicated' => array( 'وضعیت حضور داوری و نهایی شد', 'success' ),
		'closed_no_change' => array( 'بررسی حضور بدون تغییر بسته شد', 'success' ),
		'settlement_pending' => array( 'در انتظار نهایی‌شدن وضعیت حضور', 'warning' ),
		'ready_for_review' => array( 'وضعیت حضور در انتظار بررسی', 'warning' ),
		'open' => array( 'پروندهٔ حضور باز است', 'warning' ),
	);
	$outcome = $history_labels[ $delivery_state ] ?? array( 'وضعیت برگزاری ثبت نشده', 'muted' );
	if ( ! in_array( $delivery_state, array( 'completed', 'delivered', 'presumed_completed', 'cancelled' ), true ) && isset( $attendance_labels[ $attendance_state ] ) ) {
		$outcome = $attendance_labels[ $attendance_state ];
	}
	$recording_fields = function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $row['lesson_uid'] ?? '' ) ) : array();
	return array(
		'kind' => $is_booking ? 'intro' : 'term',
		'lesson_kind' => (string) ( $row['lesson_kind'] ?? '' ),
		'rescheduled' => ! $is_booking && (int) ( $row['schedule_revision_count'] ?? 1 ) > 1,
		'kind_label' => $is_booking ? 'کلاس آشنایی' : ( 'replacement' === (string) ( $row['lesson_kind'] ?? '' ) ? 'جلسهٔ جبرانی' : ( (int) ( $row['schedule_revision_count'] ?? 1 ) > 1 ? 'زمان جدید' : '' ) ),
		'state' => $state,
		'temporal_state' => $temporal,
		'delivery_state' => $delivery_state,
		'attendance_state' => $attendance_state,
		'outcome_label' => $outcome[0],
		'outcome_tone' => $outcome[1],
		'course' => $course,
		'teacher' => $teacher,
		'date' => dzn_theme_platform_calendar_time( (string) ( $row['starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'date' ),
		'day_key' => $day_key,
		'is_today' => $day_key === $today_key,
		'is_future' => $day_key > $today_key,
		'is_past' => $day_key < $today_key,
		'time' => dzn_theme_platform_calendar_time( (string) ( $row['starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'time' ) . '–' . dzn_theme_platform_calendar_time( (string) ( $row['ends_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'time' ),
		'starts_at_utc' => (string) ( $row['starts_at_utc'] ?? '' ),
		'starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $row['starts_at_utc'] ?? '' ) ),
		'timezone_label' => dzn_theme_platform_timezone_label( $timezone ),
		'calendar_export_url' => dzn_theme_platform_calendar_export_url( 'student', $row ),
		'join_available' => $join_available,
		'meet_available' => $join_available,
		'join_action_url' => admin_url( 'admin-post.php?action=' . ( $is_booking ? 'dzn_student_join_booking_class' : 'dzn_student_join_class' ) ),
		'join_nonce' => wp_create_nonce( $is_booking ? 'dzn_student_join_booking_class' : 'dzn_student_join_class' ),
		'livekit_available' => $livekit_available,
		'livekit_action_url' => dzn_theme_platform_livekit_action_url( 'student' ),
		'livekit_nonce' => dzn_theme_platform_livekit_nonce( 'student' ),
		'livekit_kind' => $is_booking ? 'booking' : 'lesson',
		'livekit_message' => $livekit_message,
		'confirmation_uid' => $is_booking ? (string) ( $row['confirmation_uid'] ?? '' ) : '',
		'intro_cancel_available' => $is_booking && 'confirmed' === (string) ( $row['confirmation_state'] ?? '' ) && $start && $now < $start,
		'intro_cancel_action_url' => $is_booking ? admin_url( 'admin-post.php?action=dzn_student_cancel_intro' ) : '',
		'intro_cancel_nonce' => $is_booking ? wp_create_nonce( 'dzn_student_cancel_intro' ) : '',
		'join_message' => $is_booking
			? dzn_theme_platform_booking_join_message( $row, $within_join )
			: ( $join_available ? '' : ( $livekit_message ?: 'ورود به کلاس در این لحظه فعال نیست.' ) ),
		'absence_available' => $absence_available,
		'absence_reported' => $absence_reported,
		'absence_resolved' => $absence_resolved,
		'absence_allocated' => $absence_allocated,
		'absence_excess' => $absence_excess,
		'absence_state' => (string) ( $row['absence_state'] ?? '' ),
		'absence_reason' => (string) ( $row['absence_reason'] ?? '' ),
		'absence_label' => $absence_label,
		'absence_message' => $absence_reported
			? ( '' !== $replacement_lesson_uid
				? 'اطلاع غیبت شما برای این جلسه ثبت شده و جلسهٔ جبرانی آن نیز ثبت شده است.'
				: ( $absence_excess
					? 'اطلاع غیبت شما ثبت شد و به مدرس اطلاع داده می‌شود؛ اما ظرفیت جلسات جبرانی این ترم تکمیل است و برای این غیبت جلسهٔ جبرانی دیگری صادر نمی‌شود. مورد برای بررسی مدیر ثبت شد.'
					: ( 'cancelled' === (string) ( $row['lifecycle_state'] ?? '' )
						? 'این کلاس لغو شده است و جبران آن از مسیر بدهی آموزشگاه بررسی می‌شود.'
						: 'اطلاع غیبت شما برای این جلسه ثبت شده است. پس از هماهنگی با مدرس، جلسهٔ جبرانی در برنامه نمایش داده می‌شود.' ) ) )
			: '',
		'replacement_lesson_uid' => $replacement_lesson_uid,
		'replacement_starts_at_utc' => $replacement_starts_at_utc,
		'replacement_date' => '' !== $replacement_starts_at_utc ? dzn_theme_platform_calendar_time( $replacement_starts_at_utc, $timezone, $calendar, $locale, 'date' ) : '',
		'replacement_time' => '' !== $replacement_starts_at_utc ? dzn_theme_platform_calendar_time( $replacement_starts_at_utc, $timezone, $calendar, $locale, 'datetime' ) : '',
		'absence_action_url' => admin_url( 'admin-post.php?action=dzn_student_report_absence' ),
		'absence_nonce' => wp_create_nonce( 'dzn_student_report_absence' ),
		'lesson_uid' => (string) ( $row['lesson_uid'] ?? '' ),
		'schedule_version_uid' => (string) ( $row['schedule_version_uid'] ?? '' ),
		'recording_uid' => (string) ( $recording_fields['recording_uid'] ?? '' ),
		'recording_available' => ! empty( $recording_fields['recording_available'] ),
		'recording_status_label' => (string) ( $recording_fields['recording_status_label'] ?? '' ),
		'recording_state' => (string) ( $recording_fields['recording_state'] ?? '' ),
	);
}

/**
 * Present one introductory session as one row.
 *
 * A confirmed booking and its provisioned introductory Lesson are two projections of the same
 * class: the booking carries the Teacher, the join window and the intro semantics, while the
 * Lesson carries delivery, attendance and recording facts. Showing both duplicates the class on
 * the Student's card. Keep the booking row and carry the Lesson's facts onto it; a Lesson with
 * no confirmed booking at the same start instant is left exactly as it is.
 *
 * The match is on the start instant because the occupancy authority never allows one Student two
 * classes at the same instant, and it is narrowed to `introductory` Lessons so a regular class can
 * never be folded into a booking.
 */
function dzn_theme_platform_merge_intro_rows( array $rows ) {
	$lesson_at = array();
	foreach ( $rows as $index => $row ) {
		if ( ! is_array( $row ) || 'intro' === ( $row['kind'] ?? '' ) ) { continue; }
		if ( 'introductory' !== (string) ( $row['lesson_kind'] ?? '' ) ) { continue; }
		$starts = (string) ( $row['starts_at_utc'] ?? '' );
		if ( '' !== $starts && ! isset( $lesson_at[ $starts ] ) ) { $lesson_at[ $starts ] = $index; }
	}
	if ( ! $lesson_at ) { return $rows; }
	$consumed = array();
	foreach ( $rows as $index => $row ) {
		if ( ! is_array( $row ) || 'intro' !== ( $row['kind'] ?? '' ) ) { continue; }
		$starts = (string) ( $row['starts_at_utc'] ?? '' );
		if ( '' === $starts || ! isset( $lesson_at[ $starts ] ) ) { continue; }
		$lesson = isset( $rows[ $lesson_at[ $starts ] ] ) && is_array( $rows[ $lesson_at[ $starts ] ] ) ? $rows[ $lesson_at[ $starts ] ] : array();
		if ( ! $lesson ) { continue; }
		foreach ( array( 'delivery_state', 'attendance_state', 'outcome_label', 'outcome_tone', 'lesson_uid', 'schedule_version_uid', 'recording_uid', 'recording_available', 'recording_status_label', 'recording_state' ) as $field ) {
			if ( array_key_exists( $field, $lesson ) ) { $rows[ $index ][ $field ] = $lesson[ $field ]; }
		}
		$consumed[ $lesson_at[ $starts ] ] = true;
	}
	if ( ! $consumed ) { return $rows; }
	$merged = array();
	foreach ( $rows as $index => $row ) {
		if ( isset( $consumed[ $index ] ) ) { continue; }
		$merged[] = $row;
	}
	return $merged;
}

/** Build and rank schedule rows: active first, then upcoming, then ended. */
function dzn_theme_platform_student_schedule_rows( array $lessons, array $booking_classes, array $enrolments, $timezone, $now, $calendar = 'gregorian', $locale = '' ) {
	$rows = array();
	foreach ( $lessons as $lesson ) {
		if ( is_array( $lesson ) ) { $rows[] = dzn_theme_platform_student_schedule_row( $lesson, false, $enrolments, $timezone, $now, $calendar, $locale ); }
	}
	foreach ( $booking_classes as $booking ) {
		if ( is_array( $booking ) ) { $rows[] = dzn_theme_platform_student_schedule_row( $booking, true, $enrolments, $timezone, $now, $calendar, $locale ); }
	}
	$rows = dzn_theme_platform_merge_intro_rows( $rows );
	$rank = array( 'in_progress' => 0, 'upcoming' => 1, 'unknown' => 2, 'ended' => 3 );
	usort( $rows, static function ( $a, $b ) use ( $rank ) {
		$order = ( $rank[ $a['temporal_state'] ] ?? 2 ) <=> ( $rank[ $b['temporal_state'] ] ?? 2 );
		if ( 0 !== $order ) { return $order; }
		return 'ended' === $a['temporal_state']
			? strcmp( (string) $b['starts_at_utc'], (string) $a['starts_at_utc'] )
			: strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] );
	} );
	return $rows;
}

/** Presentation rows for Student-owned pending reschedule proposals. */
function dzn_theme_platform_student_reschedule_proposals( array $rows, $timezone, $calendar = 'gregorian', $locale = '' ) {
	$out = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || 'student_reschedule_proposal_v1' !== ( $row['version'] ?? '' ) ) { continue; }
		$uid = trim( (string) ( $row['proposal_uid'] ?? '' ) );
		if ( '' === $uid ) { continue; }
		$kind = 'replacement' === (string) ( $row['kind'] ?? '' ) ? 'replacement' : 'reschedule';
		$out[] = array(
			'proposal_uid' => $uid,
			'kind' => $kind,
			'kind_label' => 'replacement' === $kind ? 'جلسهٔ جبرانی' : 'تغییر زمان کلاس',
			'instrument' => (string) ( $row['instrument_name'] ?? '' ),
			'teacher' => (string) ( $row['teacher_name'] ?? '' ),
			'original_date' => dzn_theme_platform_calendar_time( (string) ( $row['original_starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'date' ),
			'original_time' => dzn_theme_platform_calendar_time( (string) ( $row['original_starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'time' ),
			'original_starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $row['original_starts_at_utc'] ?? '' ) ),
			'date' => dzn_theme_platform_calendar_time( (string) ( $row['starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'date' ),
			'time' => dzn_theme_platform_calendar_time( (string) ( $row['starts_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'time' ) . '–' . dzn_theme_platform_calendar_time( (string) ( $row['ends_at_utc'] ?? '' ), $timezone, $calendar, $locale, 'time' ),
			'starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $row['starts_at_utc'] ?? '' ) ),
			'timezone_label' => dzn_theme_platform_timezone_label( $timezone ),
			'action_url' => admin_url( 'admin-post.php?action=dzn_student_reschedule_decision' ),
			'nonce' => wp_create_nonce( 'dzn_student_reschedule_decision' ),
			'decision_key' => hash( 'sha256', 'reschedule-accept|' . (string) ( $row['proposal_uid'] ?? '' ) ),
		);
	}
	return $out;
}

/**
 * Payments release flag.
 *
 * Default off. The payment owner must explicitly approve the tab and the Stripe
 * test-mode return flow before a valid obligation can expose checkout.
 */
function dzn_theme_student_payments_enabled() {
	$enabled = defined( 'DZN_THEME_STUDENT_PAYMENTS' ) && true === DZN_THEME_STUDENT_PAYMENTS;
	$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'dzn_theme_student_payments_enabled', $enabled ) : $enabled;
	return (bool) $filtered;
}

/**
 * Detect a lapsed payment plan in the stored history read.
 *
 * The commercial checkout read deliberately omits an issued offer whose window closed before any
 * instalment settled: a lapsed plan is not a debt. The history read still keeps the row, so the
 * payments screen must explain the lapse instead of claiming no plan exists.
 */
function dzn_theme_platform_lapsed_history( $history, $timezone ) {
	if ( ! is_array( $history ) || 'ok' !== ( $history['state'] ?? '' ) ) { return null; }
	$days = 0;
	$expires = '';
	foreach ( (array) ( $history['items'] ?? array() ) as $item ) {
		if ( ! is_array( $item ) || empty( $item['lapsed'] ) ) { continue; }
		$days = max( $days, (int) ( $item['days_unpaid'] ?? 0 ) );
		if ( '' === $expires && ! empty( $item['offer_expires_at'] ) ) { $expires = (string) $item['offer_expires_at']; }
	}
	if ( $days < 1 ) { return null; }
	return array(
		'days_unpaid' => $days,
		'deadline' => '' !== $expires ? dzn_theme_platform_zoned_time( $expires, 'j F Y', $timezone ) : '',
	);
}

/** Shape the commercial read for presentation without recalculating money. */
function dzn_theme_platform_student_payments_model( array $read, $timezone, $enabled = null, $history = null ) {
	if ( null === $enabled ) { $enabled = dzn_theme_student_payments_enabled(); }
	if ( ! $enabled ) {
		return array(
			'state' => 'disabled',
			'status' => 'پرداخت آنلاین هنوز برای این حساب فعال نشده است. برای پیگیری با دلنوازان تماس بگیرید.',
			'items' => array(),
			'checkout_enabled' => false,
			'obligations' => array(),
			'instalments_paid' => 0,
			'instalments_total' => 0,
			'instalment_label' => '',
			'next_instalment' => null,
			'future_term_available' => false,
			'future_term_blocker' => 'payments_disabled',
		);
	}
	$obligations = is_array( $read['obligations'] ?? null ) ? $read['obligations'] : array();
	if ( 'ok' !== ( $read['state'] ?? '' ) ) {
		return array(
			'state' => 'unavailable',
			'status' => 'وضعیت پرداخت اکنون از منبع مالی معتبر در دسترس نیست.',
			'items' => array(),
			'checkout_enabled' => false,
			'obligations' => array(),
			'instalments_paid' => 0,
			'instalments_total' => 0,
			'instalment_label' => '',
			'next_instalment' => null,
			'future_term_available' => false,
			'future_term_blocker' => 'payments_read_unavailable',
		);
	}
	if ( ! $obligations ) {
		$lapsed = dzn_theme_platform_lapsed_history( $history, $timezone );
		if ( null !== $lapsed ) {
			return array(
				'state' => 'lapsed',
				'status' => 'طرح پرداخت قبلی شما منقضی شده است.',
				'detail' => sprintf(
					'چون %s روز است پرداخت ثبت‌نام خود را انجام نداده‌اید، مهلت پرداخت این طرح به پایان رسیده است.',
					dzn_theme_platform_persian_digits( (string) $lapsed['days_unpaid'] )
				),
				'cta' => 'برای فعال‌سازی مجدد، با آموزشگاه تماس بگیرید.',
				'deadline' => $lapsed['deadline'],
				'items' => array(),
				'checkout_enabled' => false,
				'obligations' => array(),
				'instalments_paid' => 0,
				'instalments_total' => 0,
				'instalment_label' => '',
				'next_instalment' => null,
				'future_term_available' => false,
				'future_term_blocker' => 'payment_window_lapsed',
			);
		}
		return array(
			'state' => 'empty',
			'status' => 'برای این حساب، طرح پرداخت قابل نمایشی ثبت نشده است.',
			'items' => array(),
			'checkout_enabled' => false,
			'obligations' => array(),
			'instalments_paid' => 0,
			'instalments_total' => 0,
			'instalment_label' => '',
			'next_instalment' => null,
			'future_term_available' => false,
			'future_term_blocker' => 'no_payment_plan',
		);
	}
	$states = array(
		'required' => 'نیازمند پرداخت',
		'processing' => 'در حال بررسی',
		'paid' => 'پرداخت شده',
		'paid_prerequisite_pending' => 'پرداخت شده؛ قسط قبلی در انتظار است',
		'prerequisite_pending' => 'پس از قسط قبلی',
		'unavailable' => 'در دسترس نیست',
	);
	$items = array();
	$payable = false;
	$processing = false;
	$all_paid = true;
	$paid_instalments = 0;
	$next_instalment = null;
	foreach ( $obligations as $row ) {
		$minor = (int) ( $row['amount_minor'] ?? 0 );
		$currency = (string) ( $row['currency'] ?? '' );
		$formatted = class_exists( '\Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney' )
			? \Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney::format( $minor, $currency, true )
			: number_format( $minor ) . ' ' . $currency;
		$sequence = (int) ( $row['obligation_sequence'] ?? 0 );
		$term = (int) ( $row['term_sequence'] ?? 0 );
		$payment_state = (string) ( $row['payment_state'] ?? 'unavailable' );
		$action = (string) ( $row['action'] ?? '' );
		if ( in_array( $action, array( 'pay', 'continue', 'resume', 'retry' ), true ) ) { $payable = true; }
		if ( 'processing' === $payment_state ) { $processing = true; }
		$settled = in_array( $payment_state, array( 'paid', 'paid_prerequisite_pending' ), true );
		if ( $settled ) { $paid_instalments++; } else { $all_paid = false; }
		$title = ( $sequence > 0 ? 'قسط ' . $sequence : 'قسط' ) . ( $term > 0 ? ' · ترم ' . $term : '' );
		$due = ! empty( $row['due_at'] ) ? dzn_theme_platform_zoned_time( (string) $row['due_at'], 'j F Y', $timezone ) : '';
		$item = array(
			'title' => $title,
			'date' => $due,
			'amount' => $formatted,
			'state' => $states[ $payment_state ] ?? 'وضعیت نامشخص',
			'action' => $action,
			'settled' => $settled,
		);
		if ( ! $settled && null === $next_instalment ) {
			$next_instalment = array(
				'title' => $title,
				'date' => $due,
				'amount' => $formatted,
				'state' => $item['state'],
				'label' => trim( $title . ( '' !== $due ? ' · ' . $due : '' ) . ( '' !== $formatted ? ' · ' . $formatted : '' ) ),
			);
		}
		$items[] = $item;
	}
	$status = $payable
		? 'پرداخت این ترم تکمیل نشده است.'
		: ( $processing ? 'وضعیت پرداخت در حال بررسی است؛ لطفاً بعداً دوباره بررسی کنید.' : ( $all_paid ? 'پرداخت ترم تکمیل شده است.' : 'وضعیت پرداخت از منبع معتبر خوانده شد.' ) );
	$payment_state = $all_paid ? 'paid' : ( $payable ? 'payable' : ( $processing ? 'processing' : 'pending' ) );
	return array(
		'state' => 'ok',
		'status' => $status,
		'payment_state' => $payment_state,
		'items' => $items,
		'checkout_enabled' => true,
		'obligations' => $obligations,
		'instalments_paid' => $paid_instalments,
		'instalments_total' => count( $obligations ),
		'instalment_label' => count( $obligations ) > 0
			? sprintf( '%s از %s قسط پرداخت شده', dzn_theme_platform_persian_digits( (string) $paid_instalments ), dzn_theme_platform_persian_digits( (string) count( $obligations ) ) )
			: '',
		'next_instalment' => $next_instalment,
		// The Platform read exposes obligations only for an issued/accepted offer. It has no
		// future-Term obligation or advance-checkout command, so the Theme must not invent one
		// and must not create a booking as a substitute.
		'future_term_available' => false,
		'future_term_blocker' => 'future_term_obligation_not_exposed',
	);
}

/**
 * Add the future-Term advance-payment presentation to the canonical checkout read.
 *
 * No obligation, invoice, booking or charge is created here. If the Platform has already
 * issued a future-Term obligation, the existing secure checkout list is the payment surface;
 * otherwise the Student sees an honest unavailable state.
 */
function dzn_theme_platform_student_payments_with_future_term( array $payments, int $current_term_sequence ) {
	$payments['future_term_available'] = false;
	$payments['future_term_obligations'] = array();
	$payments['future_term_label'] = '';
	$payments['future_term_action_url'] = '';
	if ( 'ok' !== (string) ( $payments['state'] ?? '' ) || empty( $payments['checkout_enabled'] ) ) {
		$payments['future_term_blocker'] = 'checkout_unavailable';
		return $payments;
	}
	if ( $current_term_sequence < 1 ) {
		$payments['future_term_blocker'] = 'current_term_unknown';
		return $payments;
	}
	$future = array();
	foreach ( (array) ( $payments['obligations'] ?? array() ) as $row ) {
		if ( ! is_array( $row ) ) { continue; }
		$term_sequence = (int) ( $row['term_sequence'] ?? 0 );
		$payment_state = (string) ( $row['payment_state'] ?? '' );
		if ( $term_sequence <= $current_term_sequence || in_array( $payment_state, array( 'paid', 'paid_prerequisite_pending' ), true ) ) { continue; }
		$future[] = array(
			'term_sequence' => $term_sequence,
			'obligation_sequence' => (int) ( $row['obligation_sequence'] ?? 0 ),
			'payment_state' => $payment_state,
			'action' => (string) ( $row['action'] ?? '' ),
		);
	}
	if ( ! $future ) {
		$payments['future_term_blocker'] = 'no_future_term_obligation';
		return $payments;
	}
	$payments['future_term_available'] = true;
	$payments['future_term_obligations'] = $future;
	$payments['future_term_label'] = sprintf(
		'ترم %s · %s قسط آینده',
		dzn_theme_platform_persian_digits( (string) (int) $future[0]['term_sequence'] ),
		dzn_theme_platform_persian_digits( (string) count( $future ) )
	);
	$payments['future_term_action_url'] = '#dzn-payments-title';
	$payments['future_term_blocker'] = '';
	return $payments;
}

/** Read-only illustrative tuition allocations, independently fail-closed from checkout. */
function dzn_theme_platform_tuition_allocations( $role ) {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\Read\\TermTuitionAllocationReadService';
	if ( ! class_exists( $class ) ) { return array( 'state' => 'unavailable', 'items' => array(), 'illustrative' => true ); }
	try {
		$resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
		$service = null !== $resolver ? new $class( $resolver ) : new $class();
		return 'teacher' === $role ? $service->ownTeacher() : $service->ownStudent();
	} catch ( Throwable ) {
		return array( 'state' => 'unavailable', 'items' => array(), 'illustrative' => true );
	}
}


/**
 * The website inbox model for one authenticated portal user.
 *
 * Ownership is decided by the WordPress user link recorded on the notification row, never by a
 * query-string id. When the inbox source is unavailable the model says so instead of claiming
 * "no notifications".
 */
function dzn_theme_platform_notification_model( $timezone, $calendar, $locale, $role = 'student' ) {
	$empty = array( 'items' => array(), 'available' => false, 'unread' => 0, 'archive_url' => '', 'actions' => array() );
	if ( ! class_exists( '\Delnavazan\Platform\Portals\PortalNotificationInbox' ) ) { return $empty; }
	try {
		$inbox   = new \Delnavazan\Platform\Portals\PortalNotificationInbox();
		$support = function_exists( 'dzn_theme_support_view_context' ) ? dzn_theme_support_view_context() : null;
		$own     = null !== $support
			? $inbox->forUser( (int) ( $support['target_user_id'] ?? 0 ), 20 )
			: $inbox->forCurrentUser( 20 );
		if ( empty( $own['user_id'] ) ) { return $empty; }
		$rows  = $own['items'];
		$items = array();
		foreach ( $rows as $row ) {
			$when = function_exists( 'dzn_theme_platform_calendar_time' )
				? dzn_theme_platform_calendar_time( (string) ( $row['created_at'] ?? '' ), $timezone, $calendar, $locale, 'date_time_short' )
				: (string) ( $row['created_at'] ?? '' );
			$link = (string) ( $row['link_url'] ?? '' );
			$items[] = array(
				'id'        => (int) ( $row['id'] ?? 0 ),
				'title'     => (string) ( $row['title'] ?? '' ),
				'message'   => (string) ( $row['body'] ?? '' ),
				'message_html' => is_array( $row['button_parts'] ?? null )
					? \Delnavazan\Platform\Integrations\Notifications\NotificationButtons::portalHtml( $row['button_parts'], ! str_starts_with( $locale, 'en' ) )
					: '',
				'date'      => $when,
				'created_at'=> (string) ( $row['created_at'] ?? '' ),
				'is_unread' => ! empty( $row['is_unread'] ),
				'link_url'  => in_array( strtolower( (string) parse_url( $link, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ? $link : '',
				'category'  => (string) ( $row['category'] ?? '' ),
			);
		}
		return array(
			'items'       => $items,
			'available'   => true,
			'unread'      => (int) $own['unread'],
			'archive_url' => '',
			// The notification write endpoints act on the signed-in WordPress user.
			// They must never be offered in a Support View.
			'actions'     => null !== $support ? array() : array(
				'read_url'      => admin_url( 'admin-post.php?action=dzn_portal_notification_read' ),
				'read_nonce'    => wp_create_nonce( 'dzn_portal_notification_read' ),
				'read_all_url'  => admin_url( 'admin-post.php?action=dzn_portal_notification_read_all' ),
				'read_all_nonce'=> wp_create_nonce( 'dzn_portal_notification_read_all' ),
				'role'          => $role,
			),
		);
	} catch ( Throwable $error ) {
		return $empty;
	}
}

/**
 * Display-ready support model for the Student portal.
 *
 * The Academy creates the WhatsApp class group for a confirmed introductory lesson, so the
 * Platform, not the Theme, decides whether one exists. The Theme still refuses to render a
 * stored invite that is not the canonical https chat.whatsapp.com link, and always keeps the
 * direct support chat as the fallback.
 *
 * @param array $group Platform support_group projection.
 * @return array{group_available:bool,group_url:string,group_help:string,direct_help:string}
 */
function dzn_theme_platform_student_support_model( array $group ): array {
	$invite  = trim( (string) ( $group['invite_url'] ?? '' ) );
	$parts   = '' !== $invite ? parse_url( $invite ) : false;
	$url     = '';
	if ( is_array( $parts ) && 'https' === (string) ( $parts['scheme'] ?? '' ) && 'chat.whatsapp.com' === (string) ( $parts['host'] ?? '' ) && '' !== (string) ( $parts['path'] ?? '' ) ) {
		$url = $invite;
	}
	$context = implode( ' · ', array_values( array_filter( array( trim( (string) ( $group['teacher_name'] ?? '' ) ), trim( (string) ( $group['course_name'] ?? '' ) ) ) ) ) );
	$help    = '';
	if ( '' !== $url ) {
		$help = 'گروه واتس‌اپ کلاس شما ساخته شده است؛ هنرجو، مدرس و مدیر آموزشگاه به آن دعوت شده‌اند. اگر پیام دعوت را ندیده‌اید، از همین‌جا به گروه بپیوندید و برای هماهنگی زمان کلاس، جلسهٔ جبرانی یا هر پرسش دربارهٔ کلاس در همان گروه پیام بدهید.';
		if ( '' !== $context ) {
			$help .= ' (' . $context . ')';
		}
	}
	return array(
		'group_available' => '' !== $url,
		'group_url'       => $url,
		'group_help'      => $help,
		'direct_help'     => 'برای هماهنگی زمان کلاس و جلسهٔ جبرانی ابتدا با استاد خود صحبت کنید.',
	);
}

function dzn_theme_platform_student_model( $screen ) {
	$read = dzn_theme_platform_student_read();
	if ( 'ok' !== $read['state'] ) { return dzn_theme_platform_student_state_model( $screen, (string) $read['state'] ); }
	$data = is_array( $read['data'] ?? null ) ? $read['data'] : array();
	$lessons = is_array( $data['lessons'] ?? null ) ? $data['lessons'] : array();
	$enrolments = is_array( $data['enrolments'] ?? null ) ? $data['enrolments'] : array();
	$booking_requests = is_array( $data['booking_requests'] ?? null ) ? $data['booking_requests'] : array();
	$student_profile = is_array( $data['profile'] ?? null ) ? $data['profile'] : array();
	$support = function_exists( 'dzn_theme_support_view_context' ) ? dzn_theme_support_view_context() : null;
	if ( null !== $support && 'student' === (string) ( $support['kind'] ?? '' ) ) {
		$full_name = trim( (string) ( $student_profile['full_name'] ?? $support['display_name'] ?? '' ) );
		$parts = preg_split( '/\\s+/u', $full_name );
		$identity = array( 'full_name' => $full_name, 'first_name' => (string) ( $parts[0] ?? '' ), 'email' => (string) ( $student_profile['email'] ?? '' ) );
	} else {
		$identity = dzn_theme_platform_user_identity();
	}
	$student_timezone = (string) ( $student_profile['timezone'] ?? '' );
	if ( ! in_array( $student_timezone, timezone_identifiers_list(), true ) ) { $student_timezone = wp_timezone_string() ?: 'UTC'; }
	$student_locale = (string) ( $student_profile['locale'] ?? '' );
	$student_calendar = dzn_theme_platform_calendar_preference( $student_profile['calendar_preference'] ?? '', $student_locale );
	$booking_classes = array_values( array_filter( (array) ( $data['booking_classes'] ?? array() ), static fn( $row ) => is_array( $row ) && 'student_booking_class_v1' === ( $row['version'] ?? '' ) && 'confirmed' === ( $row['confirmation_state'] ?? '' ) ) );
	$post_intro = array_values( array_filter( (array) ( $data['post_intro'] ?? array() ), 'is_array' ) );
	// The platform projects the confirmation's wall time in the schedule timezone.
	// The continuation card belongs to the Student, so re-project it into the
	// Student's own zone and calendar before either screen branch reads it.
	foreach ( $post_intro as $intro_index => $intro_item ) {
		$intro_utc = trim( (string) ( $intro_item['intro_starts_at_utc'] ?? '' ) );
		if ( '' === $intro_utc ) { continue; }
		$intro_date = dzn_theme_platform_calendar_time( $intro_utc, $student_timezone, $student_calendar, $student_locale, 'date' );
		$intro_time = dzn_theme_platform_calendar_time( $intro_utc, $student_timezone, $student_calendar, $student_locale, 'time' );
		if ( '' === $intro_date || '' === $intro_time ) { continue; }
		$post_intro[ $intro_index ]['intro_date']     = $intro_date;
		$post_intro[ $intro_index ]['intro_time']     = $intro_time;
		$post_intro[ $intro_index ]['timezone']       = $student_timezone;
		$post_intro[ $intro_index ]['timezone_label'] = dzn_theme_platform_timezone_label( $student_timezone ) ?: $student_timezone;
	}
	$reschedule_proposals = array_values( array_filter( (array) ( $data['reschedule_proposals'] ?? array() ), 'is_array' ) );
	$reschedule_presented = dzn_theme_platform_student_reschedule_proposals( $reschedule_proposals, $student_timezone, $student_calendar, $student_locale );
	$read_health = is_array( $data['read_health'] ?? null ) ? $data['read_health'] : array();
	$read_unavailable = in_array( 'unavailable', array_map( static fn( $item ) => (string) ( $item['state'] ?? '' ), array_filter( $read_health, 'is_array' ) ), true );
	$provisioning = dzn_theme_platform_provisioning_notice( $enrolments );
	$state = dzn_theme_platform_student_portal_state( $lessons, $enrolments, $booking_requests, $booking_classes, $post_intro );
	if ( $read_unavailable && 'no_data' === $state ) { $state = 'error'; }
	if ( 'ok' !== $state ) { return dzn_theme_platform_student_state_model( $screen, $state ); }
	$now = time();
	$payments_enabled = dzn_theme_student_payments_enabled();
	$payment_history = dzn_theme_platform_student_payment_history_read();
	$commercial = $payments_enabled ? dzn_theme_platform_student_commercial_read() : array( 'state' => 'unavailable', 'obligations' => array() );
	$payments_model = dzn_theme_platform_student_payments_model( $commercial, $student_timezone, $payments_enabled, $payment_history );
	$payments_available = ! empty( $payments_model['checkout_enabled'] ) || ( 'ok' === ( $payment_history['state'] ?? '' ) && ! empty( $payment_history['items'] ) );
	$schedule_available = (bool) ( $lessons || $booking_classes );
	$navigation = dzn_theme_platform_student_navigation( $screen, $schedule_available, $payments_available );
	$active = array();
	$past = array();
	$future = array();
	foreach ( $lessons as $lesson ) {
		$temporal = dzn_theme_platform_lesson_temporal_state( $lesson, $now );
		if ( 'in_progress' === $temporal ) {
			$active[] = $lesson;
		} elseif ( 'ended' === $temporal ) {
			$past[] = $lesson;
		} elseif ( 'upcoming' === $temporal ) {
			$future[] = $lesson;
		} elseif ( $temporal && ! empty( $lesson['starts_at_utc'] ) ) {
			// A missing/invalid end must not hide a class that may still be live.
			$future[] = $lesson;
		} else {
			$past[] = $lesson;
		}
	}
	usort( $active, static fn( $a, $b ) => strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] ) );
	usort( $future, static fn( $a, $b ) => strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] ) );
	usort( $past, static fn( $a, $b ) => strcmp( (string) $b['starts_at_utc'], (string) $a['starts_at_utc'] ) );
	// History is evidence-led: a row belongs there because the Platform recorded a
	// delivery, attendance, cancellation or absence fact, not merely because its
	// clock time has passed.
	$history_lessons = array_values( array_filter( $lessons, static function ( $lesson ) use ( $now ) {
		if ( ! is_array( $lesson ) ) { return false; }
		$end = dzn_theme_platform_utc_timestamp( $lesson['ends_at_utc'] ?? '' );
		// History is the past: an advance absence report for a future occurrence belongs to the
		// upcoming timeline, never to the archive.
		if ( ! $end || $end > $now ) { return false; }
		return in_array( (string) ( $lesson['delivery_state_summary'] ?? '' ), array( 'completed', 'delivered', 'presumed_completed', 'cancelled' ), true )
			|| in_array( (string) ( $lesson['lifecycle_state'] ?? '' ), array( 'completed', 'cancelled' ), true )
			|| ! empty( $lesson['absence_reported'] )
			|| in_array( (string) ( $lesson['attendance_state_summary'] ?? '' ), array( 'settled', 'adjudicated', 'closed_no_change' ), true );
	} ) );
	usort( $history_lessons, static fn( $a, $b ) => strcmp( (string) ( $b['starts_at_utc'] ?? '' ), (string) ( $a['starts_at_utc'] ?? '' ) ) );
	$model = array(
		'available' => true,
		'state' => 'ok',
		'screen' => $screen,
		'source' => 'platform',
		'student' => array( 'first_name' => $identity['first_name'], 'full_name' => (string) ( $student_profile['full_name'] ?? $identity['full_name'] ) ),
		'navigation' => $navigation,
		'provisioning' => $provisioning,
		'support' => dzn_theme_platform_student_support_model( is_array( $data['support_group'] ?? null ) ? $data['support_group'] : array() ),
		'reschedule_proposals' => $reschedule_presented,
	);
	$student_inbox = dzn_theme_platform_notification_model( $student_timezone, $student_calendar, $student_locale, 'student' );
	$model['notifications']            = $student_inbox['items'];
	$model['notifications_available']  = $student_inbox['available'];
	$model['notification_archive_url'] = $student_inbox['archive_url'];
	$model['notification_unread_count'] = $student_inbox['unread'];
	$model['notification_actions']     = $student_inbox['actions'];
	if ( 'schedule' === $screen ) {
		$model['schedule'] = dzn_theme_platform_student_schedule_rows( $lessons, $booking_classes, $enrolments, $student_timezone, $now, $student_calendar, $student_locale );
		$model['timezone_label'] = dzn_theme_platform_timezone_label( $student_timezone );
		$schedule_enrolment = array();
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && in_array( (string) ( $candidate['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ) { $schedule_enrolment = $candidate; break; }
		}
		if ( ! $schedule_enrolment ) { $schedule_enrolment = is_array( $enrolments[0] ?? null ) ? $enrolments[0] : array(); }
		$schedule_term = dzn_theme_platform_student_term_progress( $schedule_enrolment, null, $lessons, $payments_model );
		$schedule_replacement = $schedule_term ? dzn_theme_platform_student_replacement_summary( $schedule_term, $student_timezone, $student_calendar, $student_locale ) : array();
		$model['term'] = $schedule_term ? array_merge( $schedule_term, array(
			'next_label' => '',
			'normal_replacement' => (string) ( $schedule_replacement['normal_replacement'] ?? '' ),
			'replacement_items' => (array) ( $schedule_replacement['replacement_items'] ?? array() ),
			'academy_owed_remedial' => '',
			'academy_owed_tone' => 'muted',
		) ) : array();
		$model['replacement_limit_message'] = (string) ( $schedule_term['replacement_limit_message'] ?? '' );
		return $model;
	}
	if ( 'payments' === $screen ) {
		$current_term_sequence = 0;
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && in_array( (string) ( $candidate['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ) { $current_term_sequence = (int) ( $candidate['term_sequence'] ?? 0 ); break; }
		}
		$model['payments'] = dzn_theme_platform_student_payments_with_future_term( $payments_model, $current_term_sequence );
		$model['payment_history'] = $payment_history;
		// A pending post-intro payment is a bill too: the billing screen must be able to show its
		// plan chooser (including the unpaid plan change), not only the general obligation list.
		$model['post_intro'] = $post_intro;
		return $model;
	}
	if ( 'account' === $screen ) {
		$student_contact = \Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer::pair( (string) ( $student_profile['mobile'] ?? '' ), (string) ( $student_profile['whatsapp_phone'] ?? '' ) );
		$model['profile'] = array(
			'full_name' => (string) ( $student_profile['full_name'] ?? $identity['full_name'] ),
			'email' => (string) ( $student_profile['email'] ?? $identity['email'] ),
			'mobile' => $student_contact['phone'],
			'whatsapp_phone' => $student_contact['whatsapp'],
			'timezone_label' => dzn_theme_platform_timezone_label( $student_timezone ),
			'timezone' => $student_timezone,
			'password_url' => wp_lostpassword_url(),
			'calendar' => $student_calendar,
			'calendar_preference' => (string) ( $student_profile['calendar_preference'] ?? 'auto' ),
			'action_url' => admin_url( 'admin-post.php?action=dzn_student_profile_update' ),
			'nonce' => wp_create_nonce( 'dzn_student_profile_update' ),
		);
		$model['history'] = array_map( static fn( array $lesson ) => dzn_theme_platform_history_item( $lesson, $student_calendar, $student_locale, $student_timezone ), array_slice( $history_lessons, 0, 20 ) );
		$current_enrolment = array();
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && in_array( (string) ( $candidate['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ) { $current_enrolment = $candidate; break; }
		}
		if ( ! $current_enrolment ) { $current_enrolment = is_array( $enrolments[0] ?? null ) ? $enrolments[0] : array(); }
		$term_progress = dzn_theme_platform_student_term_progress( $current_enrolment, null, $lessons, $payments_model );
		$replacement_summary = $term_progress ? dzn_theme_platform_student_replacement_summary( $term_progress, $student_timezone, $student_calendar, $student_locale ) : array();
		$model['term'] = $term_progress ? array_merge( $term_progress, array( 'next_label' => '', 'normal_replacement' => (string) ( $replacement_summary['normal_replacement'] ?? '' ), 'replacement_items' => (array) ( $replacement_summary['replacement_items'] ?? array() ), 'academy_owed_remedial' => '', 'academy_owed_tone' => 'muted' ) ) : array();
		$replacement_lessons = is_array( $current_enrolment['replacement_lessons'] ?? null ) ? $current_enrolment['replacement_lessons'] : array();
		$payment_states = array(
			'paid' => 'پرداخت ترم تکمیل شده است.',
			'payable' => 'قسط بعدی در انتظار پرداخت است.',
			'processing' => 'وضعیت پرداخت در حال بررسی است.',
			'pending' => 'وضعیت پرداخت در حال بررسی است.',
			'disabled' => 'پرداخت آنلاین برای این حساب فعال نیست.',
			'unavailable' => 'وضعیت پرداخت از منبع مالی در دسترس نیست.',
			'empty' => 'طرح پرداخت قابل نمایشی ثبت نشده است.',
			'lapsed' => 'طرح پرداخت قبلی منقضی شده است.',
		);
		$payment_state = (string) ( $payments_model['payment_state'] ?? (string) ( $payments_model['state'] ?? 'unavailable' ) );
		$payment_label = $payment_states[ $payment_state ] ?? 'وضعیت پرداخت در حال بررسی است.';
		if ( in_array( $payment_state, array( 'disabled', 'unavailable', 'empty' ), true ) ) {
			$payment_label = ! empty( $current_enrolment['payment_verified'] )
				? 'پرداخت ترم تأیید شده است.'
				: 'وضعیت پرداخت از منبع مالی در دسترس نیست.';
		}
		$next_instalment = is_array( $payments_model['next_instalment'] ?? null ) ? $payments_model['next_instalment'] : array();
		$reschedule_pending = count( array_filter( $reschedule_proposals, static function ( $row ) {
			return is_array( $row ) && in_array( (string) ( $row['state'] ?? 'pending' ), array( '', 'pending' ), true );
		} ) );
		$model['account_status'] = array(
			'active' => in_array( (string) ( $current_enrolment['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ),
			'enrolment_state' => (string) ( $current_enrolment['lifecycle_state'] ?? '' ),
			'enrolment_label' => in_array( (string) ( $current_enrolment['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ? 'فعال' : 'غیرفعال',
			'payment_verified' => ! empty( $current_enrolment['payment_verified'] ),
			'payment_state' => $payment_state,
			'payment_label' => $payment_label,
			'instalments_paid' => (int) ( $payments_model['instalments_paid'] ?? 0 ),
			'instalments_total' => (int) ( $payments_model['instalments_total'] ?? 0 ),
			'instalment_label' => (string) ( $payments_model['instalment_label'] ?? '' ),
			'next_instalment_label' => (string) ( $next_instalment['label'] ?? '' ),
			'fulfilment_state' => (string) ( $current_enrolment['fulfilment_state'] ?? 'not_applicable' ),
			'course' => (string) ( $current_enrolment['instrument_name'] ?? $current_enrolment['course_name'] ?? '' ),
			'teacher' => (string) ( $current_enrolment['teacher_name'] ?? $current_enrolment['assigned_teacher_display_reference'] ?? '' ),
			'completed' => (int) ( $term_progress['completed'] ?? 0 ),
			'remaining' => (int) ( $term_progress['remaining'] ?? 0 ),
			'total' => (int) ( $term_progress['total'] ?? 0 ),
			'cancelled' => (int) ( $term_progress['cancelled'] ?? 0 ),
			'progress_label' => (string) ( $term_progress['completed_label'] ?? '' ),
			'remaining_label' => (string) ( $term_progress['remaining_label'] ?? '' ),
			'funded_label' => (string) ( $term_progress['funded_label'] ?? '' ),
			'unpaid_label' => (string) ( $term_progress['unpaid_label'] ?? '' ),
			'cancelled_label' => (string) ( $term_progress['cancelled_label'] ?? '' ),
			'replacement_label' => (string) ( $term_progress['replacement_label'] ?? '' ),
			'replacement_allowance' => max( 0, (int) ( $current_enrolment['replacement_allowance'] ?? 0 ) ),
			'replacement_used' => max( 0, (int) ( $current_enrolment['replacement_used'] ?? 0 ) ),
			'replacement_pending_allocated' => max( 0, (int) ( $current_enrolment['replacement_pending_allocated'] ?? 0 ) ),
			'replacement_available' => max( 0, (int) ( $current_enrolment['replacement_available'] ?? $current_enrolment['replacement_remaining'] ?? 0 ) ),
			'replacement_remaining' => max( 0, (int) ( $current_enrolment['replacement_remaining'] ?? 0 ) ),
			'replacement_pending' => count( array_filter( $replacement_lessons, static fn( $row ) => is_array( $row ) && empty( $row['scheduled'] ) ) ),
			'replacement_limit_message' => (string) ( $term_progress['replacement_limit_message'] ?? '' ),
			'reschedule_pending' => $reschedule_pending,
			'reschedule_label' => $reschedule_pending > 0
				? sprintf( '%s درخواست در انتظار پاسخ', dzn_theme_platform_persian_digits( (string) $reschedule_pending ) )
				: 'درخواستی در انتظار پاسخ نیست.',
		);
		$model['recording_choices'] = dzn_theme_platform_recording_choices( 'account' );
		$model['payments'] = dzn_theme_platform_student_payments_with_future_term( $payments_model, (int) ( $current_enrolment['term_sequence'] ?? 0 ) );
		$model['payment_history'] = $payment_history;
		return $model;
	}
    $booking_temporal = static fn( $row ) => dzn_theme_platform_lesson_temporal_state( $row, $now );
    $booking_active = array_values( array_filter( $booking_classes, static fn( $row ) => 'in_progress' === $booking_temporal( $row ) ) );
    $booking_future = array_values( array_filter( $booking_classes, static function ( $row ) use ( $booking_temporal ) {
        $temporal = $booking_temporal( $row );
        $end = dzn_theme_platform_utc_timestamp( $row['ends_at_utc'] ?? '' );
        return in_array( $temporal, array( 'upcoming', 'unknown' ), true ) || ( 'ended' === $temporal && $end && $end + ( 2 * HOUR_IN_SECONDS ) >= time() );
    } ) );
	$all_future = array_merge( $active, $future, $booking_active, $booking_future );
	$temporal_rank = static function ( $row ) use ( $now ) {
		$rank = array( 'in_progress' => 0, 'upcoming' => 1, 'unknown' => 2, 'ended' => 3 );
		return $rank[ dzn_theme_platform_lesson_temporal_state( $row, $now ) ] ?? 2;
	};
	usort( $all_future, static function ( $a, $b ) use ( $temporal_rank ) {
		$rank = $temporal_rank( $a ) <=> $temporal_rank( $b );
		return 0 !== $rank ? $rank : strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] );
	} );
	$next = $all_future[0] ?? null;
	$is_booking = is_array( $next ) && 'student_booking_class_v1' === ( $next['version'] ?? '' );
	$next_start = $next ? dzn_theme_platform_utc_timestamp( $next['starts_at_utc'] ?? '' ) : false;
	$enrolment = array();
	if ( $next && ! $is_booking ) {
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['enrolment_uid'] ?? '' ) === ( $next['enrolment_uid'] ?? '' ) ) { $enrolment = $candidate; break; }
		}
	}
	if ( ! $enrolment ) {
		foreach ( $enrolments as $candidate ) {
			if ( is_array( $candidate ) && in_array( (string) ( $candidate['lifecycle_state'] ?? '' ), array( 'current', 'authorised' ), true ) ) { $enrolment = $candidate; break; }
		}
	}
	if ( ! $enrolment ) { $enrolment = is_array( $enrolments[0] ?? null ) ? $enrolments[0] : array(); }
    $next_end = $next ? dzn_theme_platform_utc_timestamp( $next['ends_at_utc'] ?? '' ) : false;
    $within_join_window = dzn_theme_platform_within_join_window( $next_start, $next_end, $now );
	// Lesson schedules are UTC facts. Students always see them in their own
	// canonical profile timezone, never in the teacher's schedule timezone.
	$display_timezone = $student_timezone;
	$model['announcement'] = array();
    if (function_exists('dzn_theme_configuration_announcement')) { $configured_announcement = dzn_theme_configuration_announcement('student'); if (is_array($configured_announcement)) $model['announcement'] = $configured_announcement; }
	$model['booking_requests'] = array_values( array_filter( $booking_requests, static fn( $row ) => is_array( $row ) && 'student_booking_request_v1' === ( $row['version'] ?? '' ) ) );
	$upcoming_livekit_available = $next ? dzn_theme_platform_livekit_available( 'student', $next, $is_booking, $within_join_window ) : false;
	$upcoming_join_available = $next ? ( $upcoming_livekit_available || dzn_theme_platform_meet_available( $next, $is_booking, $within_join_window ) ) : false;
	$upcoming_livekit_message = $next ? dzn_theme_platform_livekit_message( $next, $is_booking, $within_join_window, $upcoming_livekit_available, $upcoming_join_available ) : '';
	$next_absence_reported = ! $is_booking && $next && ! empty( $next['absence_reported'] );
	$next_absence_resolved = ! $is_booking && $next && ! empty( $next['absence_resolved'] );
	$next_absence_allocated = ! $is_booking && $next && ! empty( $next['absence_allocated'] );
	$next_absence_excess = ! $is_booking && $next && ! empty( $next['absence_excess'] );
	$next_replacement_uid = ! $is_booking && $next ? (string) ( $next['replacement_lesson_uid'] ?? '' ) : '';
	$next_replacement_start = ! $is_booking && $next ? (string) ( $next['replacement_starts_at_utc'] ?? '' ) : '';
	$next_absence_reason = ! $is_booking && $next ? (string) ( $next['absence_reason'] ?? '' ) : '';
	$next_absence_label = '';
	if ( $next_absence_reported ) {
		if ( 'student_disputes_class' === $next_absence_reason ) {
			$next_absence_label = $next_absence_resolved ? 'اعتراض ثبت‌شده · بررسی‌شده' : 'اعتراض ثبت‌شده · در انتظار بررسی';
		} elseif ( '' !== $next_replacement_uid ) {
			$next_absence_label = 'غیبت اعلام‌شده · جلسهٔ جبرانی ثبت شد';
		} elseif ( $next_absence_excess ) {
			$next_absence_label = 'غیبت اعلام‌شده · ظرفیت جبرانی ترم تکمیل است · بررسی مدیر';
		} elseif ( 'cancelled' === (string) ( $next['lifecycle_state'] ?? '' ) ) {
			$next_absence_label = 'غیبت اعلام‌شده · کلاس لغو شده · بررسی آموزشگاه';
		} else {
			$next_absence_label = 'غیبت اعلام‌شده · در انتظار هماهنگی جلسهٔ جبرانی';
		}
	}
	$model['upcoming_lesson'] = $next ? array(
		'presentation_state' => $is_booking
			? ( 'ended' === $booking_temporal( $next ) ? 'ended' : ( 'in_progress' === $booking_temporal( $next ) ? 'in_progress' : ( $within_join_window ? 'starting_soon' : 'upcoming' ) ) )
			: dzn_theme_platform_lesson_state( $next, $now ),
		'lifecycle_state' => (string) ( $next['lifecycle_state'] ?? '' ),
		'schedule_state' => 'confirmed',
		'attendance_state' => (string) ( $next['attendance_state_summary'] ?? '' ),
		'entitlement_state' => $is_booking ? 'free_introductory' : 'standard',
		'course' => (string) ( $next['instrument_name'] ?? '' ) !== '' ? (string) $next['instrument_name'] : ( (string) ( $next['course_name'] ?? '' ) !== '' ? (string) $next['course_name'] : (string) ( $next['course_reference'] ?? '' ) ),
		'teacher' => $is_booking ? (string) ( $next['teacher_name'] ?? $next['teacher_display_reference'] ?? '' ) : (string) ( $enrolment['teacher_name'] ?? $enrolment['assigned_teacher_display_reference'] ?? '' ),
		'date' => dzn_theme_platform_calendar_time( $next['starts_at_utc'] ?? '', $display_timezone, $student_calendar, $student_locale, 'date' ),
		'time' => dzn_theme_platform_calendar_time( $next['starts_at_utc'] ?? '', $display_timezone, $student_calendar, $student_locale, 'time' ) . '–' . dzn_theme_platform_calendar_time( $next['ends_at_utc'] ?? '', $display_timezone, $student_calendar, $student_locale, 'time' ),
		'timezone_label' => dzn_theme_platform_timezone_label( $display_timezone ),
		'starts_at_utc' => (string) ( $next['starts_at_utc'] ?? '' ),
		'starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $next['starts_at_utc'] ?? '' ) ),
		'join_available' => $upcoming_join_available,
		'meet_available' => $upcoming_join_available,
		'join_action_url' => admin_url( 'admin-post.php?action=' . ( $is_booking ? 'dzn_student_join_booking_class' : 'dzn_student_join_class' ) ),
		'join_nonce' => wp_create_nonce( $is_booking ? 'dzn_student_join_booking_class' : 'dzn_student_join_class' ),
		'livekit_available' => $upcoming_livekit_available,
		'livekit_action_url' => dzn_theme_platform_livekit_action_url( 'student' ),
		'livekit_nonce' => dzn_theme_platform_livekit_nonce( 'student' ),
		'livekit_kind' => $is_booking ? 'booking' : 'lesson',
		'livekit_message' => $upcoming_livekit_message,
		'confirmation_uid' => $is_booking ? (string) ( $next['confirmation_uid'] ?? '' ) : '',
		'join_message' => $is_booking
			? dzn_theme_platform_booking_join_message( $next, $within_join_window )
			: ( $upcoming_join_available ? '' : ( $upcoming_livekit_message ?: 'ورود به کلاس در این لحظه فعال نیست.' ) ),
		// Action eligibility is not evidence that an absence was reported. The
		// label follows an explicit Platform fact only.
		'absence_available' => ! $is_booking && in_array( (string) ( $next['lifecycle_state'] ?? '' ), array( 'authorised', 'completed' ), true ) && 'settled' !== (string) ( $next['attendance_state_summary'] ?? '' ) && empty( $next['absence_final'] ) && ! $next_absence_reported && ! $next_absence_resolved,
		'absence_reported' => $next_absence_reported,
		'absence_resolved' => $next_absence_resolved,
		'absence_allocated' => $next_absence_allocated,
		'absence_excess' => $next_absence_excess,
		'absence_state' => (string) ( $next['absence_state'] ?? '' ),
		'absence_label' => $next_absence_label,
		'absence_message' => $next_absence_reported
			? ( '' !== $next_replacement_uid
				? 'اطلاع غیبت شما برای این جلسه ثبت شده و جلسهٔ جبرانی آن نیز ثبت شده است.'
				: ( $next_absence_excess
					? 'اطلاع غیبت شما ثبت شد و به مدرس اطلاع داده می‌شود؛ اما ظرفیت جلسات جبرانی این ترم تکمیل است و برای این غیبت جلسهٔ جبرانی دیگری صادر نمی‌شود. مورد برای بررسی مدیر ثبت شد.'
					: ( 'cancelled' === (string) ( $next['lifecycle_state'] ?? '' )
						? 'این کلاس لغو شده است و جبران آن از مسیر بدهی آموزشگاه بررسی می‌شود.'
						: 'اطلاع غیبت شما برای این جلسه ثبت شده است. پس از هماهنگی با مدرس، جلسهٔ جبرانی در برنامه نمایش داده می‌شود.' ) ) )
			: '',
		'replacement_lesson_uid' => $next_replacement_uid,
		'replacement_starts_at_utc' => $next_replacement_start,
		'absence_action_url' => admin_url( 'admin-post.php?action=dzn_student_report_absence' ),
		'absence_nonce' => wp_create_nonce( 'dzn_student_report_absence' ),
		'lesson_uid' => (string) ( $next['lesson_uid'] ?? '' ),
		'schedule_version_uid' => (string) ( $next['schedule_version_uid'] ?? '' ),
		'recording_uid' => (string) ( ( function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $next['lesson_uid'] ?? '' ) ) : array() )['recording_uid'] ?? '' ),
		'recording_available' => ! empty( ( function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $next['lesson_uid'] ?? '' ) ) : array() )['recording_available'] ),
		'recording_status_label' => (string) ( ( function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $next['lesson_uid'] ?? '' ) ) : array() )['recording_status_label'] ?? '' ),
		'recording_state' => (string) ( ( function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $next['lesson_uid'] ?? '' ) ) : array() )['recording_state'] ?? '' ),
		'calendar_export_url' => dzn_theme_platform_calendar_export_url( 'student', $next ),
		'notice' => $is_booking ? 'کلاس آشناییٔ رایگان شما تأیید شده است.' : ( 'in_progress' === dzn_theme_platform_lesson_temporal_state( $next, $now ) ? 'این کلاس همین حالا در جریان است.' : ( ( $upcoming_livekit_available || $upcoming_join_available ) ? 'دسترسی ورود برای این کلاس مجاز است؛ پیوند امن در مرحلهٔ اتصال اقدام ارائه می‌شود.' : '' ) ),
		'owed_session_label' => '',
	) : array( 'presentation_state' => 'none' );
	// An upcoming introductory booking must not suppress the active Term timeline.
	// Term progress belongs to the current Enrolment and is independent of the type
	// of the next chronological class.
	$model['terms'] = dzn_theme_platform_student_term_models( $enrolments, $lessons, $next, $display_timezone, $student_calendar, $student_locale, $now, $payments_model );
	$model['term'] = $model['terms'][0] ?? array();
	$model['schedule'] = dzn_theme_platform_student_schedule_rows( $lessons, $booking_classes, $enrolments, $student_timezone, $now, $student_calendar, $student_locale );
	$model['timezone_label'] = dzn_theme_platform_timezone_label( $student_timezone );
	$model['history'] = array_map( static fn( array $lesson ) => dzn_theme_platform_history_item( $lesson, $student_calendar, $student_locale, $student_timezone ), array_slice( $history_lessons, 0, 5 ) );
	$model['read_health'] = $read_health;
	$model['post_intro'] = $post_intro;
	return $model;
}
add_filter( 'dzn_theme_student_portal_view_model', function( $model, $screen ) {
	return $model ?? dzn_theme_platform_student_model( $screen );
}, 10, 2 );

/** Display-ready recording/research self-service state for an authenticated Student. */
function dzn_theme_platform_recording_choices( string $context = 'account' ): array {
	$class = '\\Delnavazan\\Platform\\Portals\\RecordingDecisionUiReadService';
	if ( ! class_exists( $class ) ) { return array( 'available' => false, 'reason' => 'platform_unavailable', 'context' => $context, 'recording' => array(), 'research' => array(), 'forms' => array(), 'information_url' => home_url( '/recording-and-research/' ), 'status' => '' ); }
	$locale = function_exists( 'get_user_locale' ) ? (string) get_user_locale() : 'en';
	try { return ( new $class() )->student( $context, str_starts_with( $locale, 'fa' ) ? 'fa' : 'en' ); }
	catch ( Throwable ) { return array( 'available' => false, 'reason' => 'recording_ui_unavailable', 'context' => $context, 'recording' => array(), 'research' => array(), 'forms' => array(), 'information_url' => home_url( '/recording-and-research/' ), 'status' => '' ); }
}

/** Display-ready Teacher recording-terms state. */
function dzn_theme_platform_teacher_recording_terms( string $context = 'onboarding' ): array {
	$class = '\\Delnavazan\\Platform\\Portals\\RecordingDecisionUiReadService';
	if ( ! class_exists( $class ) ) { return array( 'available' => false, 'linked' => false, 'reason' => 'platform_unavailable', 'accepted' => false, 'notices' => array(), 'information_url' => home_url( '/recording-and-research/' ), 'status' => '' ); }
	try { return ( new $class() )->teacher( $context ); }
	catch ( Throwable ) { return array( 'available' => false, 'linked' => false, 'reason' => 'recording_ui_unavailable', 'accepted' => false, 'notices' => array(), 'information_url' => home_url( '/recording-and-research/' ), 'status' => '' ); }
}

function dzn_theme_platform_teacher_state_model( $screen, $state ) {
	return array(
		'available'  => false,
		'state'      => $state,
		'reason'     => dzn_theme_platform_portal_read_reason(),
		'screen'     => $screen,
		'source'     => 'platform',
		'teacher'    => array(),
		'navigation' => array(),
	);
}

function dzn_theme_platform_teacher_read_state( $from_utc = null, $to_utc = null ) {
	if ( ! is_user_logged_in() ) { dzn_theme_platform_portal_read_reason( 'portal_principal_required' ); return array( 'state' => 'signed_out', 'reason' => 'portal_principal_required' ); }
	$service = dzn_theme_platform_portal_service();
	if ( ! $service ) { dzn_theme_platform_portal_read_reason( 'platform_unavailable' ); return array( 'state' => 'error', 'reason' => 'platform_unavailable' ); }
	try {
		$data = ( null !== $from_utc && null !== $to_utc ) ? $service->teacher( (string) $from_utc, (string) $to_utc ) : $service->teacher();
		dzn_theme_platform_portal_read_reason( '' );
		return array( 'state' => 'ok', 'data' => $data );
	} catch ( Throwable $e ) {
		$reason = (string) $e->getMessage();
		$unlinked = array( 'portal_principal_unresolved', 'portal_principal_ambiguous', 'portal_principal_kind_not_permitted' );
		$state = in_array( $reason, $unlinked, true ) ? 'not_linked' : ( 'teacher_onboarding_required' === $reason ? 'onboarding_required' : 'error' );
		if ( function_exists( 'dzn_theme_support_view_context' ) && null !== dzn_theme_support_view_context() ) {
			$reason .= ' @ ' . basename( (string) $e->getFile() ) . ':' . (int) $e->getLine();
		}
		dzn_theme_platform_portal_read_reason( $reason );
		return array( 'state' => $state, 'reason' => $reason );
	}
}


function dzn_theme_platform_google_state( $teacher_id ) {
	// Classroom access is provisioned by Delnavazan; no Teacher Google connection is requested.
	return 'managed_centrally';
}

/** Legacy Teacher Google status notices are no longer produced or displayed. */
function dzn_theme_platform_google_notice() {
	return null;
}

function dzn_theme_platform_teacher_day_offs() {
	if ( function_exists( 'dzn_theme_support_view_context' ) && null !== dzn_theme_support_view_context() ) { return array(); }
	$class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAvailabilityService';
	if ( ! class_exists( $class ) ) { return array(); }
	try { return ( new $class() )->upcomingOwnExceptions(); } catch ( Throwable ) { return array(); }
}

/** The shared golden-hour windows, with the structural defaults as a fail-safe fallback. */
function dzn_theme_platform_demand_regions() {
	$policy = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourPolicyService';
	if ( class_exists( $policy ) ) {
		try { return ( new $policy() )->coverageWindows(); } catch ( Throwable $e ) {}
	}
	return class_exists( '\\Delnavazan\\Platform\\Core\\Application\\AcademyDemandWindowRule' )
		? \Delnavazan\Platform\Core\Application\AcademyDemandWindowRule::regions()
		: array();
}

/**
 * Teacher-local golden-hour bonus visual.
 *
 * Finance owns the resolved policy. This helper only projects its active bonus
 * windows into the Teacher's local calendar; no academy clock or other Teacher's
 * availability is exposed here.
 */
function dzn_theme_platform_teacher_golden_bonus( $teacher_timezone, $calendar = 'gregorian', $locale = '' ) {
	$timezone = trim( (string) $teacher_timezone );
	$fallback = array(
		'state' => 'unavailable',
		'enabled' => false,
		'percentage' => 0,
		'percentage_label' => '0',
		'timezone' => $timezone,
		'timezone_label' => function_exists( 'dzn_theme_platform_timezone_label' ) ? dzn_theme_platform_timezone_label( $timezone ) : $timezone,
		'has_windows' => false,
		'days' => array(),
	);
	$policy_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourPolicyService';
	$rule_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourRule';
	$projection_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourTeacherWindowProjection';
	if ( ! class_exists( $policy_class ) || ! class_exists( $rule_class ) || ! class_exists( $projection_class ) ) { return $fallback; }
	try {
		$policy = ( new $policy_class() )->resolveAt( $rule_class::GLOBAL_IRAN_KEY, gmdate( 'Y-m-d H:i:s' ) );
		$data = $projection_class::forPolicy( $policy, $timezone, new DateTimeImmutable( 'today', new DateTimeZone( $timezone ) ), 7, true );
		$data['timezone_label'] = dzn_theme_platform_timezone_label( $timezone );
		foreach ( (array) ( $data['days'] ?? array() ) as &$day ) {
			$date = (string) ( $day['date'] ?? '' );
			if ( '' === $date ) { continue; }
			try {
				$noon = new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( $timezone ) );
				$day['date_label'] = dzn_theme_platform_calendar_time( $noon->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ), $timezone, $calendar, $locale, 'month_day' );
			} catch ( Throwable $e ) {
				$day['date_label'] = $date;
			}
		}
		unset( $day );
		return $data;
	} catch ( Throwable $e ) {
		return $fallback;
	}
}

/**
 * Read-only induction summary for the dashboard, settings and finance screens.
 *
 * This never records a visit or completion and never affects access. If the educational service
 * is unavailable, the portal omits the card instead of inventing progress.
 */
/**
 * Configured Golden Hour windows in the Teacher's local timezone.
 *
 * The planner must show the actual effective-dated policy an administrator
 * configured, not the structural coverage defaults. `bonusOnly=false` keeps the
 * designated windows visible even while the pay bonus itself is disabled.
 */
function dzn_theme_platform_teacher_golden_windows( $teacher_timezone, $days = 7 ) {
	$timezone = trim( (string) $teacher_timezone );
	$fallback = array( 'state' => 'unavailable', 'enabled' => false, 'percentage_label' => '0', 'timezone' => $timezone, 'days' => array() );
	$policy_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourPolicyService';
	$rule_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourRule';
	$projection_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourTeacherWindowProjection';
	if ( ! class_exists( $policy_class ) || ! class_exists( $rule_class ) || ! class_exists( $projection_class ) ) { return $fallback; }
	try {
		$policy = ( new $policy_class() )->resolveAt( $rule_class::GLOBAL_IRAN_KEY, gmdate( 'Y-m-d H:i:s' ) );
		$data = $projection_class::forPolicy( $policy, $timezone, new DateTimeImmutable( 'today', new DateTimeZone( $timezone ) ), max( 1, min( 14, (int) $days ) ), false );
		$data['timezone'] = $timezone;
		return $data;
	} catch ( Throwable $error ) {
		return $fallback;
	}
}

function dzn_theme_platform_teacher_induction_hub(): ?array {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\Induction\\TeacherInductionService';
	if ( ! class_exists( $class ) ) { return null; }
	try { return ( new $class() )->hubForUser(); } catch ( Throwable ) { return null; }
}

function dzn_theme_platform_teacher_induction_url( string $moduleId = '' ): string {
	return add_query_arg( 'teacher-view', 'induction', home_url( '/teacher-portal/' ) );
}

/** Safe operational failure metadata; tolerate older portal test stubs. */
function dzn_theme_platform_portal_failed_read( string $service, Throwable $error ): array {
	$class = '\\Delnavazan\\Platform\\Portals\\PortalAuthenticatedReadService';
	if ( class_exists( $class ) && method_exists( $class, 'failedRead' ) ) {
		return $class::failedRead( $service, $error );
	}
	$correlation = bin2hex( random_bytes( 8 ) );
	$payload = array(
		'correlation_id' => $correlation,
		'service' => $service,
		'severity' => 'error',
		'timestamp' => gmdate( 'c' ),
		'exception_class' => get_class( $error ),
	);
	error_log( '[dzn_portal_read_failed] ' . json_encode( $payload ) );
	if ( function_exists( 'do_action' ) ) { do_action( 'dzn_portal_read_failed', $payload ); }
	return array( 'state' => 'unavailable', 'correlation_id' => $correlation );
}

/** Execute an owned optional read; a valid empty result is different from a failure. */
function dzn_theme_platform_teacher_optional_read( string $service, callable $reader, array &$read_health ): array {
	try {
		$rows = $reader();
		if ( ! is_array( $rows ) ) { throw new UnexpectedValueException( 'portal_read_shape_invalid' ); }
		$read_health[ $service ] = array( 'state' => 'ok' );
		return $rows;
	} catch ( Throwable $error ) {
		$read_health[ $service ] = dzn_theme_platform_portal_failed_read( $service, $error );
		return array();
	}
}

/** Legacy teacher pending-booking read adapter retained for existing consumers. */
function dzn_theme_platform_teacher_booking_requests() {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\BookingTeacherDeliveryService';
	if ( ! class_exists( $class ) ) { return array(); }
	try { return ( new $class() )->ownPending(); } catch ( Throwable ) { return array(); }
}

/** Teacher-scoped unmatched requests for courses the Teacher is eligible to teach. */
function dzn_theme_platform_teacher_open_booking_requests() {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherOpenBookingRequestReadService';
	if ( ! class_exists( $class ) ) { return array(); }
	try { return ( new $class() )->own(); } catch ( Throwable ) { return array(); }
}

/** Explicit availability state of one Student preference for the Teacher's informed choice. */
function dzn_theme_platform_teacher_preference_models( $request, $teacher_timezone, $teacher_calendar, $teacher_locale, bool $claim_window = false ) {
	$models = array();
	$offered = (int) ( $request->requested_time_id ?? 0 );
	$now = gmdate( 'Y-m-d H:i:s' );
	foreach ( (array) ( $request->requested_times ?? array() ) as $preference ) {
		if ( ! is_array( $preference ) ) { continue; }
		$coverage = (string) ( $preference['coverage'] ?? 'outside' );
		if ( ! in_array( $coverage, array( 'preferred', 'requestable', 'outside' ), true ) ) { $coverage = 'outside'; }
		$starts_at = (string) ( $preference['starts_at_utc'] ?? '' );
		$label = dzn_theme_platform_calendar_time( $starts_at, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' );
		$available = 'outside' !== $coverage;
		// The open board keeps a request visible until T−12h so a Teacher can still
		// decline it, but a claim is a new offer and needs the 16h offer lead. Mark
		// the preference so the card never offers a time the claim authority will
		// reject; assigned requests keep the 1h projection-only acceptance rule.
		$claimable = ! $claim_window || ! class_exists( '\\Delnavazan\\Platform\\Core\\Application\\BookingLeadTimePolicy' )
			|| \Delnavazan\Platform\Core\Application\BookingLeadTimePolicy::isStartOfferable( $starts_at, $now );
		$models[] = array(
			'id' => (int) ( $preference['id'] ?? 0 ),
			'label' => $label,
			'date_label' => dzn_theme_platform_calendar_time( $starts_at, $teacher_timezone, $teacher_calendar, $teacher_locale, 'date' ),
			'time_label' => dzn_theme_platform_calendar_time( $starts_at, $teacher_timezone, $teacher_calendar, $teacher_locale, 'time' ),
			'starts_at_iso' => '' !== $starts_at ? dzn_theme_platform_iso_instant( $starts_at ) : '',
			'coverage' => $coverage,
			'tone' => $available ? 'available' : 'outside',
			'coverage_label' => $available ? 'هماهنگ با برنامهٔ شما' : 'خارج از برنامهٔ زمانی شما',
			'available' => $available,
			'claimable' => $claimable,
			'offered' => $offered > 0 && (int) ( $preference['id'] ?? 0 ) === $offered,
		);
	}
	return $models;
}

/** Persian remaining-time label for the 24-hour Teacher response window. */
function dzn_theme_platform_teacher_response_remaining_label( int $seconds ): string {
	if ( $seconds <= 0 ) { return 'مهلت پاسخ گذشته است'; }
	$hours = intdiv( $seconds, 3600 );
	$minutes = intdiv( $seconds % 3600, 60 );
	if ( $hours > 0 ) {
		return dzn_theme_platform_persian_digits( $hours ) . ' ساعت و ' . dzn_theme_platform_persian_digits( $minutes ) . ' دقیقه مانده';
	}
	return dzn_theme_platform_persian_digits( max( 1, $minutes ) ) . ' دقیقه مانده';
}

/**
 * Resume onboarding at the first incomplete server step.
 *
 * Steps: 1 welcome, 2 profile, 3 availability, 4 review, 5 staff decision.
 * A query parameter may move backwards to review an earlier step, but it can
 * never skip ahead of the first incomplete profile/availability requirement.
 * Step 5 is a read-only status view and remains reachable after submission.
 */
function dzn_theme_platform_teacher_onboarding_step( array $onboarding, $requested = 0 ) {
	$requested = (int) $requested;
	$state = (string) ( $onboarding['state'] ?? 'linked_pending' );
	$profileComplete = 'complete' === (string) ( $onboarding['profile_state'] ?? '' );
	$availabilityComplete = 'complete' === (string) ( $onboarding['availability_state'] ?? '' );
	$server = $profileComplete ? ( $availabilityComplete ? 4 : 3 ) : 2;
	$submitted = in_array( $state, array( 'pending_review', 'returned', 'rejected', 'active', 'offboarded' ), true );
	if ( $requested < 1 ) {
		if ( $submitted ) { return 5; }
		if ( ! $profileComplete && 'linked_pending' === $state && '' === trim( (string) ( $onboarding['profile']['display_name'] ?? '' ) ) && empty( $onboarding['availability_rules'] ) ) { return 1; }
		return $server;
	}
	if ( 1 === $requested ) { return 1; }
	if ( 5 === $requested ) { return $submitted ? 5 : $server; }
	return min( $server, max( 2, $requested ) );
}

function dzn_theme_platform_teacher_instrument_availability( $teacher_id, array $catalogue ) {
	$out = array(); $days = array( 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه', 7 => 'یکشنبه' );
	if ( (int) $teacher_id < 1 ) return $out;
	try { $repo = new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAvailabilityRepository(); } catch ( Throwable ) { return $out; }
	$groups = array();
	foreach ( $catalogue as $row ) { if ( ! empty( $row->selected ) ) $groups[ (int) $row->instrument_id ] = (string) $row->instrument; }
	foreach ( $groups as $instrument_id => $instrument_name ) {
		try { $rules = $repo->activeRules( (int) $teacher_id, (int) $instrument_id ); } catch ( Throwable ) { $rules = array(); }
		$configured = false; try { $configured = $repo->instrumentConfigured( (int) $teacher_id, (int) $instrument_id ); } catch ( Throwable ) {}
		$out[ $instrument_id ] = array( 'instrument_id' => $instrument_id, 'instrument' => $instrument_name, 'configured' => $configured, 'rules' => array_map( static function ( $rule ) use ( $days ) {
			$weekday = (int) $rule->weekday;
			return array( 'id' => (int) $rule->id, 'weekday' => $weekday, 'day' => $days[ $weekday ] ?? '', 'start' => substr( (string) $rule->local_start_time, 0, 5 ), 'end' => substr( (string) $rule->local_end_time, 0, 5 ), 'blocks' => array( substr( (string) $rule->local_start_time, 0, 5 ) . '–' . substr( (string) $rule->local_end_time, 0, 5 ) ) );
		}, $rules ) );
	}
	return $out;
}

function dzn_theme_platform_teacher_unique_weekly_minutes( array $instrument_availability ): int {
	$days = array();
	foreach ( $instrument_availability as $schedule ) foreach ( (array) ( $schedule['rules'] ?? array() ) as $rule ) {
		$day = (int) ( $rule['weekday'] ?? 0 ); $start = (int) substr( (string) ( $rule['start'] ?? '' ), 0, 2 ) * 60 + (int) substr( (string) ( $rule['start'] ?? '' ), 3, 2 ); $end = (int) substr( (string) ( $rule['end'] ?? '' ), 0, 2 ) * 60 + (int) substr( (string) ( $rule['end'] ?? '' ), 3, 2 );
		if ( $day >= 1 && $day <= 7 && $end > $start ) $days[ $day ][] = array( $start, $end );
	}
	$total = 0;
	foreach ( $days as $intervals ) {
		usort( $intervals, static fn( $a, $b ) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1] ); $merged = array();
		foreach ( $intervals as $interval ) { $last = count( $merged ) - 1; if ( $last >= 0 && $interval[0] <= $merged[ $last ][1] ) $merged[ $last ][1] = max( $merged[ $last ][1], $interval[1] ); else $merged[] = $interval; }
		foreach ( $merged as $interval ) $total += $interval[1] - $interval[0];
	}
	return $total;
}

/**
 * Aggregate coverage-clock data for the signed-in Teacher.
 *
 * The clock is the shared admin coverage projection: one instrument, a 24-hour
 * dial and seven weekday rings. The Teacher model only receives aggregate
 * capacity; student identity and other Teachers' names never cross this boundary.
 */
function dzn_theme_platform_teacher_coverage_clock( $teacher_id, $timezone, $calendar ) {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\InstrumentCoverageClockReadService';
	if ( ! class_exists( $class ) || (int) $teacher_id < 1 ) { return array(); }
	$date = isset( $_GET['coverage_date'] ) && is_scalar( $_GET['coverage_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['coverage_date'] ) ) : '';
	try {
		return ( new $class() )->teacher( (int) $teacher_id, array(
			'date' => preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ? $date : '',
			'calendar' => in_array( $calendar, array( 'persian', 'gregorian' ), true ) ? $calendar : 'gregorian',
		) );
	} catch ( Throwable $error ) {
		return array( 'status' => 'unavailable', 'message' => 'پوشش ساز در حال حاضر قابل محاسبه نیست. زمان‌های تدریس شما تغییری نکرده است.' );
	}
}

/**
 * Build the single instrument-aware planner payload for the Teacher portal.
 *
 * The planner is the only availability editor. It owns the weekly schedule
 * ranges, the Golden Hour bands and the aggregate coverage-gap bands. All money
 * and booking authority remains in the canonical services.
 *
 * @return array<string,mixed>
 */
function dzn_theme_platform_teacher_availability_planner( $teacher_id, array $catalogue, array $golden, array $coverage, int $student_intake_minutes, string $timezone_label, array $booked_bands = array() ) {
	$planner_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAvailabilityPlanner';
	if ( ! class_exists( $planner_class ) ) { return array( 'available' => false, 'message' => 'برنامه‌ریز زمان تدریس در دسترس نیست.' ); }
	$repository_class = '\\Delnavazan\\Platform\\Core\\Infrastructure\\Repository\\TeacherAvailabilityRepository';
	if ( ! class_exists( $repository_class ) ) { return array( 'available' => false, 'message' => 'برنامه‌ریز زمان تدریس در دسترس نیست.' ); }
	try { $repository = new $repository_class(); } catch ( Throwable $error ) { return array( 'available' => false, 'message' => 'برنامه‌ریز زمان تدریس در دسترس نیست.' ); }

	$groups = array();
	foreach ( $catalogue as $row ) {
		if ( ! empty( $row->selected ) ) { $groups[ (int) $row->instrument_id ] = (string) $row->instrument; }
	}
	$instruments = array();
	$schedule_minutes = array();
	$weekly_minutes = array();
	foreach ( $groups as $instrument_id => $instrument_name ) {
		$instrument_id = (int) $instrument_id;
		try {
			$configured = $repository->instrumentConfigured( (int) $teacher_id, $instrument_id );
			$rules = $repository->activeRules( (int) $teacher_id, $instrument_id );
		} catch ( Throwable $error ) {
			// An unreadable projection is unavailable, never an intentionally empty
			// schedule. Returning no editor prevents a failed read from being saved as
			// an empty week once storage recovers.
			return array( 'available' => false, 'message' => 'برنامهٔ هفتگی در این لحظه خوانده نشد و هیچ تغییری ذخیره نشد. کمی بعد دوباره تلاش کنید؛ زمان‌های تدریس شما تغییری نکرده است.' );
		}
		$explicit = array_values( array_filter( (array) $rules, static fn( $rule ) => isset( $rule->instrument_id ) && null !== $rule->instrument_id && (int) $rule->instrument_id === $instrument_id ) );
		$inherited = $configured ? array() : array_values( array_filter( (array) $rules, static fn( $rule ) => ! isset( $rule->instrument_id ) || null === $rule->instrument_id ) );
		if ( $configured ) { $status = $explicit ? 'explicit' : 'empty'; $source = $explicit; }
		elseif ( $explicit ) { $status = 'explicit'; $source = $explicit; }
		else { $status = 'inherit'; $source = $inherited; }

		$by_day = $planner_class::editorRanges( $source );
		$schedule_minutes[ $instrument_id ] = array();
		for ( $weekday = 1; $weekday <= 7; $weekday++ ) { $schedule_minutes[ $instrument_id ][ $weekday ] = array(); }
		foreach ( $source as $rule ) {
			$weekday = (int) ( $rule->weekday ?? 0 );
			$start = $planner_class::minute( (string) ( $rule->local_start_time ?? '' ) );
			$end = $planner_class::minute( (string) ( $rule->local_end_time ?? '' ) );
			if ( $weekday < 1 || $weekday > 7 || null === $start || null === $end || $end <= $start ) { continue; }
			$schedule_minutes[ $instrument_id ][ $weekday ][] = array( 'start' => $start, 'end' => $end );
		}
		$total = 0;
		for ( $weekday = 1; $weekday <= 7; $weekday++ ) {
			// The overview arithmetic merges adjacent/overlapping hours; the editable
			// rows above keep every saved period distinct.
			$schedule_minutes[ $instrument_id ][ $weekday ] = $planner_class::mergeIntervals( $schedule_minutes[ $instrument_id ][ $weekday ] );
			foreach ( $schedule_minutes[ $instrument_id ][ $weekday ] as $interval ) { $total += (int) $interval['end'] - (int) $interval['start']; }
		}
		$instruments[ $instrument_id ] = array(
			'id' => $instrument_id,
			'name' => $instrument_name,
			'status' => $status,
			'inherited' => 'inherit' === $status,
			'days' => $by_day,
			'weekly_minutes' => $total,
		);
		$weekly_minutes[ $instrument_id ] = $total;
	}

	$golden_windows = dzn_theme_platform_teacher_golden_windows( (string) ( $golden['timezone'] ?? 'UTC' ) );
	$golden_by_day = array();
	for ( $weekday = 1; $weekday <= 7; $weekday++ ) { $golden_by_day[ $weekday ] = array(); }
	foreach ( (array) ( $golden_windows['days'] ?? array() ) as $day ) {
		if ( ! is_array( $day ) ) { continue; }
		$weekday = (int) ( $day['weekday'] ?? 0 );
		if ( $weekday < 1 || $weekday > 7 ) { continue; }
		foreach ( (array) ( $day['intervals'] ?? array() ) as $interval ) {
			if ( ! is_array( $interval ) ) { continue; }
			$start = $planner_class::minute( (string) ( $interval['start'] ?? '' ) );
			$end = $planner_class::minute( (string) ( $interval['end'] ?? '' ) );
			if ( null === $start ) { continue; }
			if ( null === $end || $end === 0 ) { $end = 1440; }
			if ( $end <= $start ) { continue; }
			$golden_by_day[ $weekday ][] = array( 'start' => $planner_class::clock( $start ), 'end' => $planner_class::clock( $end ) );
		}
	}
	$gap_bands = array();
	$coverage_instruments = array();
	foreach ( (array) ( $coverage['instruments'] ?? array() ) as $row ) {
		if ( ! is_array( $row ) || ! isset( $row['id'] ) ) { continue; }
		$coverage_instruments[ (int) $row['id'] ] = $row;
	}
	foreach ( $instruments as $instrument_id => $instrument ) {
		$gap_bands[ $instrument_id ] = array();
		for ( $weekday = 1; $weekday <= 7; $weekday++ ) { $gap_bands[ $instrument_id ][ $weekday ] = array(); }
		$row = $coverage_instruments[ $instrument_id ] ?? null;
		if ( ! is_array( $row ) ) { continue; }
		$clocks = (array) ( $row['clocks'] ?? array() );
		foreach ( $clocks as $weekday => $clock ) {
			$weekday = (int) $weekday;
			if ( $weekday < 1 || $weekday > 7 || ! is_array( $clock ) ) { continue; }
			$segments = (array) ( $clock['visual_segments'] ?? array() );
			$runs = array();
			foreach ( $segments as $index => $segment ) {
				if ( ! is_array( $segment ) ) { continue; }
				$start = (int) ( $segment['minute'] ?? ( $index * 30 ) );
				$end = $start + 30;
				$state = (int) ( $segment['state'] ?? 2 );
				$level = 0 === $state ? 'gap' : ( 1 === $state ? 'limited' : ( 4 === $state ? 'partial' : '' ) );
				if ( '' === $level ) { continue; }
				$last = count( $runs ) - 1;
				if ( $last >= 0 && $runs[ $last ]['level'] === $level && $runs[ $last ]['end'] === $start ) { $runs[ $last ]['end'] = $end; }
				else { $runs[] = array( 'start' => $start, 'end' => $end, 'level' => $level ); }
			}
			foreach ( $runs as $run ) { $gap_bands[ $instrument_id ][ $weekday ][] = array( 'start' => $planner_class::clock( (int) $run['start'] ), 'end' => $planner_class::clock( (int) $run['end'] ), 'level' => (string) $run['level'] ); }
		}
	}

	$golden_minutes = array();
	foreach ( $golden_by_day as $weekday => $intervals ) {
		$numeric = array();
		foreach ( (array) $intervals as $interval ) {
			$start = $planner_class::minute( (string) ( $interval['start'] ?? '' ) );
			$end = $planner_class::minute( (string) ( $interval['end'] ?? '' ) );
			if ( null !== $start && null !== $end && $end > $start ) { $numeric[] = array( 'start' => $start, 'end' => $end ); }
		}
		$golden_minutes[ (int) $weekday ] = $planner_class::mergeIntervals( $numeric );
		$golden_by_day[ (int) $weekday ] = $planner_class::clockIntervals( $golden_minutes[ (int) $weekday ] );
	}
	$overview = $planner_class::overview( $schedule_minutes, $golden_minutes, $student_intake_minutes );

	return array(
		'available' => true,
		'instruments' => $instruments,
		'golden_bands' => $golden_by_day,
		'gap_bands' => $gap_bands,
		'booked_bands' => $booked_bands,
		'overview' => $overview,
		'weekly_minutes' => array_sum( $weekly_minutes ),
		'timezone_label' => $timezone_label,
		'golden_label' => (string) ( $golden_windows['percentage_label'] ?? $golden['percentage_label'] ?? '' ),
		'golden_policy_timezone' => (string) ( $golden_windows['policy_timezone'] ?? '' ),
		'golden_enabled' => ! empty( $golden_windows['enabled'] ),
		'golden_configured' => ! empty( $golden_windows['configured'] ),
		'golden_effective_from' => (string) ( $golden_windows['effective_from'] ?? '' ),
		'gap_available' => ! empty( $coverage_instruments ),
		'week_label' => function_exists( 'wp_date' ) ? wp_date( 'j M' ) : '',
	);
}

function dzn_theme_platform_teacher_week_intake_minutes( array $classes, string $timezone ): int {
	$zone = new DateTimeZone( $timezone ?: 'UTC' );
	$week = '\\Delnavazan\\Platform\\Core\\Application\\InstrumentCoverageWeek';
	$today = ( new DateTimeImmutable( 'today', $zone ) )->format( 'Y-m-d' );
	$startDate = class_exists( $week ) ? $week::start( $today ) : ( new DateTimeImmutable( 'monday this week', $zone ) )->format( 'Y-m-d' );
	$start = new DateTimeImmutable( $startDate . ' 00:00:00', $zone );
	$end = $start->modify( '+7 days' );
	$total = 0;
	foreach ( $classes as $row ) {
		if ( ! is_array( $row ) ) { continue; }
		$started = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' );
		$ended = dzn_theme_platform_utc_timestamp( $row['occupied_ends_at_utc'] ?? '' ) ?: dzn_theme_platform_utc_timestamp( $row['ends_at_utc'] ?? '' );
		if ( ! $started || ! $ended || $ended <= $started ) { continue; }
		$local = ( new DateTimeImmutable( '@' . $started ) )->setTimezone( $zone );
		if ( $local < $start || $local >= $end ) { continue; }
		$total += (int) round( ( $ended - $started ) / 60 );
	}
	return $total;
}

/**
 * Existing class occupancy for the planner's inner ring, in Teacher-local time.
 *
 * This is the same representative week used by the intake metric. Only the
 * Teacher's own classes are shown; no student identity crosses this boundary.
 *
 * @return array<int,list<array{start:string,end:string}>>
 */
function dzn_theme_platform_teacher_booked_bands( array $classes, string $timezone ): array {
	$zone = new DateTimeZone( $timezone ?: 'UTC' );
	$week = '\\Delnavazan\\Platform\\Core\\Application\\InstrumentCoverageWeek';
	$today = ( new DateTimeImmutable( 'today', $zone ) )->format( 'Y-m-d' );
	$startDate = class_exists( $week ) ? $week::start( $today ) : ( new DateTimeImmutable( 'monday this week', $zone ) )->format( 'Y-m-d' );
	$weekStart = new DateTimeImmutable( $startDate . ' 00:00:00', $zone );
	$weekEnd = $weekStart->modify( '+7 days' );
	$bands = array();
	for ( $weekday = 1; $weekday <= 7; $weekday++ ) { $bands[ $weekday ] = array(); }
	foreach ( $classes as $row ) {
		if ( ! is_array( $row ) ) { continue; }
		$started = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' );
		$ended = dzn_theme_platform_utc_timestamp( $row['occupied_ends_at_utc'] ?? '' ) ?: dzn_theme_platform_utc_timestamp( $row['ends_at_utc'] ?? '' );
		if ( ! $started || ! $ended || $ended <= $started ) { continue; }
		$localStart = ( new DateTimeImmutable( '@' . $started ) )->setTimezone( $zone );
		$localEnd = ( new DateTimeImmutable( '@' . $ended ) )->setTimezone( $zone );
		if ( $localEnd <= $weekStart || $localStart >= $weekEnd ) { continue; }
		$cursor = ( $localStart < $weekStart ? $weekStart : $localStart )->setTime( 0, 0, 0 );
		$last = ( $localEnd > $weekEnd ? $weekEnd : $localEnd )->setTime( 0, 0, 0 );
		while ( $cursor <= $last ) {
			$dayStart = $cursor;
			$dayEnd = $cursor->modify( '+1 day' );
			$segmentStart = max( $localStart, $dayStart );
			$segmentEnd = min( $localEnd, $dayEnd );
			if ( $segmentEnd > $segmentStart ) {
				$weekday = (int) $dayStart->format( 'N' );
				$startMinute = (int) $segmentStart->format( 'H' ) * 60 + (int) $segmentStart->format( 'i' );
				$endMinute = $segmentEnd >= $dayEnd ? 1440 : ( (int) $segmentEnd->format( 'H' ) * 60 + (int) $segmentEnd->format( 'i' ) );
				if ( $endMinute > $startMinute ) {
					$bands[ $weekday ][] = array(
						'start' => sprintf( '%02d:%02d', intdiv( $startMinute, 60 ), $startMinute % 60 ),
						'end' => $endMinute >= 1440 ? '24:00' : sprintf( '%02d:%02d', intdiv( $endMinute, 60 ), $endMinute % 60 ),
					);
				}
			}
			$cursor = $dayEnd;
		}
	}
	$planner_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAvailabilityPlanner';
	for ( $weekday = 1; $weekday <= 7; $weekday++ ) {
		$numeric = array();
		foreach ( $bands[ $weekday ] as $band ) {
			$start = class_exists( $planner_class ) ? $planner_class::minute( (string) $band['start'] ) : null;
			$end = class_exists( $planner_class ) ? $planner_class::minute( (string) $band['end'] ) : null;
			if ( null !== $start && null !== $end && $end > $start ) { $numeric[] = array( 'start' => $start, 'end' => $end ); }
		}
		$bands[ $weekday ] = class_exists( $planner_class ) ? $planner_class::clockIntervals( $numeric ) : $bands[ $weekday ];
	}
	return $bands;
}

/**
 * The operator's live to-do lists for the Teacher portal.
 *
 * Read-only projection over the canonical booking, onboarding and statement reads. Each list
 * fails independently so the screen stays usable when one source is unavailable.
 *
 * @return array{intros:array<int,array<string,mixed>>,onboarding:array<int,array<string,mixed>>,payments:array<int,array<string,mixed>>,failed:array<string,bool>}
 */
function dzn_theme_platform_owner_followups_data() {
	$service = '\\Delnavazan\\Platform\\Core\\Application\\OwnerFollowupReadService';
	$data = array( 'intros' => array(), 'onboarding' => array(), 'payments' => array(), 'failed' => array() );
	if ( ! class_exists( $service ) ) {
		$data['failed'] = array( 'intros' => true, 'onboarding' => true, 'payments' => true );
		return $data;
	}
	$reader = new $service();
	foreach ( array( 'intros' => 'introsWithoutTeacher', 'onboarding' => 'onboardingOutstanding', 'payments' => 'unpaidStatements' ) as $key => $method ) {
		try {
			$data[ $key ] = $reader->{$method}();
		} catch ( Throwable $e ) {
			$data['failed'][ $key ] = true;
		}
	}
	return $data;
}

/**
 * Localized Teacher recovery copy for a rejected, expired or failed reschedule proposal.
 *
 * @return array{message:string,due:string,primary:string,request_kind:string,escalated:bool,failed:bool,expired:bool,retryable:bool,failure_code:string}
 */
function dzn_theme_platform_teacher_reschedule_attention_copy( array $declined, string $proposed_when ) {
	$rejections = max( 1, (int) ( $declined['rejection_count'] ?? 1 ) );
	$escalated = $rejections >= 3;
	$request_kind = (string) ( $declined['request_kind'] ?? 'reschedule' );
	$proposal_state = (string) ( $declined['proposal_state'] ?? '' );
	$failed = 'failed' === $proposal_state;
	$expired = 'expired' === $proposal_state;
	$failure_code = (string) ( $declined['failure_code'] ?? '' );
	$failure_messages = array(
		'teacher_unavailable' => array( 'در زمان بررسی دوباره، این زمان خارج از ساعات در دسترس مدرس بود؛ جلسه بدون تغییر ماند. با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.', true ),
		'stale_schedule_version' => array( 'زمان کلاس هم‌زمان تغییر کرده بود و پیشنهاد قبلی منقضی شد. صفحه را تازه کنید و در صورت نیاز زمان تازه‌ای پیشنهاد دهید.', true ),
		'student_slot_conflict' => array( 'زمان پیشنهادی با کلاس دیگری از هنرجو تداخل داشت؛ جلسه بدون تغییر ماند. با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.', true ),
		'teacher_slot_conflict' => array( 'زمان پیشنهادی با کلاس دیگری از مدرس تداخل داشت؛ جلسه بدون تغییر ماند. زمان تازه‌ای پیشنهاد دهید.', true ),
		'reschedule_proposal_expired' => array( 'مهلت پاسخ هنرجو به این پیشنهاد به پایان رسید؛ جلسه بدون تغییر ماند. با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.', true ),
		'reschedule_start_not_future' => array( 'زمان پیشنهادی گذشته است؛ جلسه بدون تغییر ماند. زمان تازه‌ای در آینده پیشنهاد دهید.', true ),
		'schedule_start_not_future' => array( 'زمان جلسه دیگر در آینده نیست و از این مسیر قابل تغییر زمان نیست. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'schedule_unchanged' => array( 'زمان پیشنهادی با زمان فعلی کلاس یکسان بود؛ جلسه بدون تغییر ماند. زمان دیگری پیشنهاد دهید.', true ),
		'term_not_current' => array( 'ترم این جلسه دیگر جاری نیست؛ تغییر زمان از پرتال مدرس ممکن نیست. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'stale_teacher_assignment' => array( 'دسترسی مدرس این جلسه تغییر کرده است؛ پیش از هر اقدام با مدیر آموزشگاه هماهنگ کنید.', false ),
		'teacher_not_available' => array( 'دسترسی مدرس برای این تغییر زمان فعال نیست؛ جلسه بدون تغییر ماند. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'lesson_not_schedulable' => array( 'این جلسه دیگر قابل تغییر زمان نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'delivery_outcome_exists' => array( 'برای این جلسه گزارش برگزاری ثبت شده و تغییر زمان آن مجاز نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'enrolment_not_schedulable' => array( 'ثبت‌نام این جلسه قابل تغییر زمان نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'canonical_lesson_required' => array( 'این جلسه در وضعیت معتبر زمان‌بندی برای تغییر زمان نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'canonical_enrolment_required' => array( 'ثبت‌نام این جلسه در وضعیت معتبر تغییر زمان نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'protected_interval_mismatch' => array( 'این زمان با یک تعهد ظرفیت ثبت‌شدهٔ کلاس مغایرت داشت؛ جلسه بدون تغییر ماند. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'protected_interval_missing' => array( 'این زمان با یک تعهد ظرفیت ثبت‌شدهٔ کلاس مغایرت داشت؛ جلسه بدون تغییر ماند. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'protected_interval_teacher_mismatch' => array( 'این زمان با یک تعهد ظرفیت ثبت‌شدهٔ کلاس مغایرت داشت؛ جلسه بدون تغییر ماند. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'commercial_capacity_integrity_conflict' => array( 'این زمان با یک تعهد ظرفیت ثبت‌شدهٔ کلاس مغایرت داشت؛ جلسه بدون تغییر ماند. با مدیر آموزشگاه هماهنگ کنید.', false ),
		'canonical_lesson_integrity_conflict' => array( 'وضعیت این جلسه نیازمند بررسی مدیر آموزشگاه است؛ پیش از ارسال زمان تازه با مدیر هماهنگ کنید.', false ),
		'canonical_schedule_integrity_conflict' => array( 'وضعیت زمان‌بندی این جلسه نیازمند بررسی مدیر آموزشگاه است؛ پیش از ارسال زمان تازه با مدیر هماهنگ کنید.', false ),
		'direct_term_checkout_open' => array( 'وضعیت پرداخت این ترم در حال نهایی‌شدن است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_attendance_unresolved' => array( 'پیش از ثبت جلسهٔ جبرانی باید وضعیت حضور هنرجو روشن شود؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_entitlement_exhausted' => array( 'سهمیهٔ جلسات جبرانی این ترم تمام شده است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_allocation_exhausted' => array( 'سهمیهٔ جلسات جبرانی این ترم تمام شده است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_already_issued' => array( 'برای این جلسه پیش‌تر جلسهٔ جبرانی صادر شده است؛ زمان تازه ارسال نکنید و با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_already_confirmed' => array( 'زمان جلسهٔ جبرانی این جلسه پیش‌تر تأیید شده است؛ زمان تازه ارسال نکنید.', false ),
		'replacement_not_owed_delivered' => array( 'بر اساس گزارش معتبر این کلاس برگزار شده و جلسهٔ جبرانی مجاز نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_academy_owed' => array( 'این جلسه باید از مسیر جبران آموزشگاه بررسی شود؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'attendance_outcome_disputed' => array( 'وضعیت حضور این جلسه مورد اعتراض است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'attendance_outcome_final' => array( 'وضعیت حضور این جلسه قطعی شده است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_origin_not_eligible' => array( 'این جلسه شرایط صدور جلسهٔ جبرانی را ندارد؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_origin_already_claimed' => array( 'برای این جلسه پیش‌تر جلسهٔ جبرانی ایجاد شده است؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_commit_result_invalid' => array( 'ثبت جلسهٔ جبرانی کامل نشد؛ پیش از تلاش دوباره با مدیر آموزشگاه هماهنگ کنید.', false ),
		'reschedule_system_actor_unconfigured' => array( 'سامانهٔ زمان‌بندی برای این تغییر آماده نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'reschedule_system_actor_invalid' => array( 'سامانهٔ زمان‌بندی برای این تغییر آماده نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_system_actor_unconfigured' => array( 'سامانهٔ جلسهٔ جبرانی برای این تغییر آماده نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
		'replacement_system_actor_invalid' => array( 'سامانهٔ جلسهٔ جبرانی برای این تغییر آماده نیست؛ با مدیر آموزشگاه هماهنگ کنید.', false ),
	);
	$failure = $failure_messages[ $failure_code ] ?? array( 'پیشنهاد قبلی به دلیل محدودیتی بسته شد و جلسه بدون تغییر ماند. پیش از ارسال زمان تازه، علت را با مدیر آموزشگاه بررسی کنید.', false );
	$failure_message = (string) $failure[0];
	$failure_retryable = ! empty( $failure[1] );
	$reason_message = $expired
		? 'مهلت پاسخ هنرجو به پیشنهاد قبلی به پایان رسید و جلسه بدون تغییر ماند. با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.'
		: ( $failed
			? $failure_message
			: 'هنرجو زمان پیشنهادی ' . $proposed_when . ' را رد کرد. با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.' );
	if ( $escalated ) {
		$message = 'هنرجو سه بار زمان پیشنهادی را رد کرده است. این مورد به مدیر ارجاع شده تا زمان کلاس را بررسی و در صورت نیاز دستی اصلاح کند. تا هماهنگی مدیر زمان تازه نفرستید.';
		if ( $failed || $expired ) { $message .= ' علت بسته‌شدن پیشنهاد اخیر: ' . $reason_message; }
	} else {
		$message = $reason_message;
	}
	$retryable = ! $escalated && ( $failed ? $failure_retryable : true );
	$terminal_failure = $failed && ! $failure_retryable;
	return array(
		'message' => $message,
		'due' => $escalated ? 'ارجاع به مدیر' : ( $terminal_failure ? 'نیازمند بررسی مدیر' : 'نیازمند زمان تازه' ),
		'primary' => $escalated ? 'در انتظار اقدام مدیر' : ( $terminal_failure ? 'بررسی با مدیر آموزشگاه' : ( 'replacement' === $request_kind ? 'ارسال زمان جلسهٔ جبرانی' : 'ارسال زمان تازه' ) ),
		'request_kind' => $request_kind,
		'escalated' => $escalated,
		'failed' => $failed,
		'expired' => $expired,
		'retryable' => $retryable,
		'failure_code' => $failure_code,
	);
}

function dzn_theme_platform_teacher_model( $screen ) {
	$support = function_exists( 'dzn_theme_support_view_context' ) ? dzn_theme_support_view_context() : null;
	if ( null !== $support && 'teacher' === (string) ( $support['kind'] ?? '' ) ) {
		$full_name = trim( (string) ( $support['display_name'] ?? '' ) );
		$parts = preg_split( '/\\s+/u', $full_name );
		$identity = array( 'full_name' => $full_name, 'first_name' => (string) ( $parts[0] ?? '' ), 'email' => '' );
	} else {
		$identity = dzn_theme_platform_user_identity();
	}
	$google_notice = dzn_theme_platform_google_notice();
	$base_url = home_url( '/teacher-portal/' );
	$nav = array(
		array( 'screen' => 'classes', 'label' => 'کلاس‌ها', 'url' => add_query_arg( 'teacher-view', 'classes', $base_url ), 'current' => 'classes' === $screen ),
		array( 'screen' => 'finance', 'label' => 'مالی', 'url' => add_query_arg( 'teacher-view', 'finance', $base_url ), 'current' => 'finance' === $screen ),
		array( 'screen' => 'settings', 'label' => 'تنظیمات', 'url' => add_query_arg( 'teacher-view', 'settings', $base_url ), 'current' => 'settings' === $screen ),
	);
	$followups_authority = '\\Delnavazan\\Platform\\Core\\Application\\OwnerFollowupAuthority';
	$is_followup_operator = class_exists( $followups_authority ) && $followups_authority::isOperator();
	if ( $is_followup_operator ) {
		$nav[] = array( 'screen' => 'followups', 'label' => 'پیگیری‌های نیما', 'url' => add_query_arg( 'teacher-view', 'followups', $base_url ), 'current' => 'followups' === $screen );
	}
	$onboarding_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherOnboardingService';
	$onboarding = null;
	if ( class_exists( $onboarding_class ) ) {
		try {
			$target_user = null !== $support && 'teacher' === (string) ( $support['kind'] ?? '' ) ? (int) ( $support['target_user_id'] ?? 0 ) : null;
			$onboarding = ( new $onboarding_class() )->currentForUser( $target_user );
		} catch ( Throwable $e ) { $onboarding = null; }
	}
	if ( 'onboarding' === $screen ) {
		if ( ! $onboarding ) { return dzn_theme_platform_teacher_state_model( $screen, 'not_linked' ); }
		$name = (string) ( $onboarding['profile']['display_name'] ?? $identity['full_name'] );
		$parts = preg_split( '/\\s+/u', trim( $name ) );
		$requested_step = isset($_GET['onboarding-step']) ? absint(wp_unslash($_GET['onboarding-step'])) : 0;
		$server_step = dzn_theme_platform_teacher_onboarding_step( $onboarding, 0 );
		$step = dzn_theme_platform_teacher_onboarding_step( $onboarding, $requested_step );
		$onboarding_timezone = (string) ( $onboarding['profile']['timezone'] ?? '' );
		if ( ! in_array( $onboarding_timezone, timezone_identifiers_list(), true ) ) { $onboarding_timezone = 'Asia/Tehran'; }
		$onboarding_locale = (string) ( $onboarding['profile']['locale'] ?? 'fa_IR' );
		$stored_calendar_preference = (string) ( $onboarding['profile']['calendar_preference'] ?? '' );
		$onboarding_calendar = '' !== $stored_calendar_preference ? dzn_theme_platform_calendar_preference( $stored_calendar_preference, $onboarding_locale ) : 'persian';
		$onboarding_golden = dzn_theme_platform_teacher_golden_bonus( $onboarding_timezone, $onboarding_calendar, $onboarding_locale );
		$onboarding_catalogue = dzn_theme_platform_teacher_catalogue();
		$onboarding_instrument_availability = dzn_theme_platform_teacher_instrument_availability( (int) ( $onboarding['teacher_id'] ?? 0 ), $onboarding_catalogue );
		$onboarding_display_availability = array();
		foreach ( $onboarding_instrument_availability as $schedule ) foreach ( (array) ( $schedule['rules'] ?? array() ) as $rule ) $onboarding_display_availability[] = $rule + array( 'state' => 'preferred', 'booked' => '' );
		$onboarding_rules = array_values( array_filter( (array) ( $onboarding['availability_rules'] ?? array() ), static fn( $rule ) => is_array( $rule ) && in_array( (string) ( $rule['state'] ?? '' ), array( 'preferred', 'requestable' ), true ) ) );
		$onboarding_summary = array( 'weekly_minutes' => 0, 'golden_minutes' => 0, 'golden' => $onboarding_golden );
		$availability_summary_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAvailabilitySummary';
		if ( class_exists( $availability_summary_class ) ) {
			try { $onboarding_summary = $availability_summary_class::build( $onboarding_rules, $onboarding_golden ); $onboarding_golden = (array) ( $onboarding_summary['golden'] ?? $onboarding_golden ); } catch ( Throwable ) {}
		}
		$onboarding_summary['weekly_minutes'] = dzn_theme_platform_teacher_unique_weekly_minutes( $onboarding_instrument_availability );
		$onboarding_coverage_clock = dzn_theme_platform_teacher_coverage_clock( (int) ( $onboarding['teacher_id'] ?? 0 ), $onboarding_timezone, $onboarding_calendar );
		$onboarding_planner = dzn_theme_platform_teacher_availability_planner(
			(int) ( $onboarding['teacher_id'] ?? 0 ),
			$onboarding_catalogue,
			$onboarding_golden,
			$onboarding_coverage_clock,
			0,
			dzn_theme_platform_timezone_label( $onboarding_timezone )
		);
		$onboarding_availability = array_map( static function ( $rule ) {
			$days = array( 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه', 7 => 'یکشنبه' );
			return array(
				'id' => (int) $rule['id'], 'day' => $days[ (int) $rule['weekday'] ] ?? '', 'weekday' => (int) $rule['weekday'],
				'blocks' => array( substr( (string) $rule['local_start_time'], 0, 5 ) . '–' . substr( (string) $rule['local_end_time'], 0, 5 ) ),
				'start' => substr( (string) $rule['local_start_time'], 0, 5 ), 'end' => substr( (string) $rule['local_end_time'], 0, 5 ),
				'state' => (string) $rule['state'], 'booked' => '',
			);
		}, $onboarding_rules );
		$onboarding_contact = \Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer::pair( (string) ( $onboarding['profile']['phone'] ?? '' ), (string) ( $onboarding['profile']['whatsapp_phone'] ?? '' ) );
		return array(
			'available' => true, 'screen' => 'onboarding', 'source' => 'platform',
			'teacher' => array( 'first_name' => (string) ( $parts[0] ?? $name ), 'full_name' => $name ),
			'navigation' => $nav, 'current_step' => $step, 'max_step' => $server_step, 'onboarding' => $onboarding,
			'golden_bonus' => $onboarding_golden,
			'availability_summary' => $onboarding_summary,
			'availability_planner' => $onboarding_planner,
			'coverage_clock' => $onboarding_coverage_clock,
			'profile' => array(
				'name' => (string) ( $onboarding['profile']['display_name'] ?? $identity['full_name'] ), 'persian_name' => (string) ( $onboarding['profile']['persian_name'] ?? '' ),
				'english_name' => (string) ( $onboarding['profile']['english_name'] ?? '' ), 'email' => (string) ( $onboarding['profile']['email'] ?? $identity['email'] ),
				'mobile' => $onboarding_contact['phone'], 'whatsapp_phone' => $onboarding_contact['whatsapp'],
				'country_code' => (string) ( $onboarding['profile']['country_code'] ?? '' ) ?: 'IR', 'city' => (string) ( $onboarding['profile']['city'] ?? '' ),
				'locale' => $onboarding_locale, 'timezone' => $onboarding_timezone, 'timezone_label' => dzn_theme_platform_timezone_label( $onboarding_timezone ),
				'calendar' => $onboarding_calendar, 'calendar_preference' => $stored_calendar_preference ?: 'persian',
			),
			'profile_edit_action' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_profile' ),
			'google_state' => 'managed_centrally',
			'availability_available' => true,
			'availability' => $onboarding_display_availability ?: $onboarding_availability,
			'availability_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_availability_rule' ),
			'availability_retire_url' => admin_url( 'admin-post.php?action=dzn_teacher_availability_retire' ),
			'availability_retire_nonce' => wp_create_nonce( 'dzn_teacher_availability_retire' ),
			'availability_nonce' => wp_create_nonce( 'dzn_teacher_availability_rule' ),
			'actions' => array(
				'profile' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_profile' ),
				'availability_profile' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_availability_profile' ),
				'availability_rule' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_availability_rule' ),
				'copy_day' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_copy_day' ),
				'instruments' => admin_url( 'admin-post.php?action=dzn_teacher_instruments' ),
				'submit' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_submit' ),
			),
			'instruments' => $onboarding_catalogue,
			'instrument_availability' => $onboarding_instrument_availability,
			'day_offs' => dzn_theme_platform_teacher_day_offs(),
			'accepting_state' => dzn_theme_platform_teacher_accepting( (int) ( $onboarding['teacher_id'] ?? 0 ) ),
			'recording_terms' => dzn_theme_platform_teacher_recording_terms( 'onboarding' ),
		);
	}
	if ( ! $onboarding ) { return dzn_theme_platform_teacher_state_model( $screen, 'not_linked' ); }
	if ( 'active' !== $onboarding['state'] || 'ready' !== $onboarding['readiness_state'] ) { return dzn_theme_platform_teacher_state_model( $screen, 'onboarding_required' ); }
	if ( 'induction' === $screen ) {
		$induction_class = '\\Delnavazan\\Platform\\Core\\Application\\Induction\\TeacherInductionService';
		if ( ! class_exists( $induction_class ) ) {
			return dzn_theme_platform_teacher_state_model( $screen, 'error' );
		}
		$teacher_name = trim( (string) ( $onboarding['profile']['persian_name'] ?? '' ) );
		if ( '' === $teacher_name ) { $teacher_name = trim( (string) ( $onboarding['profile']['display_name'] ?? '' ) ); }
		if ( '' === $teacher_name ) { $teacher_name = (string) $identity['full_name']; }
		$teacher_parts = preg_split( '/\\s+/u', trim( $teacher_name ) );
		try {
			$hub = ( new $induction_class() )->hubForUser();
		} catch ( Throwable $error ) {
			return dzn_theme_platform_teacher_state_model( $screen, 'error' );
		}
		$base = add_query_arg( 'teacher-view', 'induction', $base_url );
		$continue_url = $base;
		return array(
			'available' => true, 'screen' => 'induction', 'source' => 'platform',
			'teacher' => array( 'first_name' => (string) ( $teacher_parts[0] ?? $teacher_name ), 'full_name' => $teacher_name ),
			'navigation' => $nav,
			'induction' => $hub,
			'induction_hub_url' => $base,
			'induction_continue_url' => $continue_url,
			'induction_support_url' => dzn_theme_whatsapp_link( 'درود، از راهنمای سریع تدریس پرتال مدرس دلنوازان پیام می‌دهم و به راهنمایی نیاز دارم.' ),
		);
	}
	$teacher_timezone = (string) ( $onboarding['profile']['timezone'] ?? wp_timezone_string() ?: 'UTC' );
	if ( ! in_array( $teacher_timezone, timezone_identifiers_list(), true ) ) { $teacher_timezone = wp_timezone_string() ?: 'UTC'; }
	$teacher_locale = (string) ( $onboarding['profile']['locale'] ?? 'fa_IR' );
	$teacher_calendar = dzn_theme_platform_calendar_preference( $onboarding['profile']['calendar_preference'] ?? '', $teacher_locale );
	$teacher_name = trim( (string) ( $onboarding['profile']['persian_name'] ?? '' ) );
	if ( '' === $teacher_name ) { $teacher_name = trim( (string) ( $onboarding['profile']['display_name'] ?? '' ) ); }
	if ( '' === $teacher_name ) { $teacher_name = (string) $identity['full_name']; }
	$teacher_name_parts = preg_split( '/\\s+/u', trim( $teacher_name ) );
	$teacher_first_name = (string) ( $teacher_name_parts[0] ?? $teacher_name );
	$day_window = in_array( $screen, array( 'home', 'classes' ), true ) ? dzn_theme_platform_teacher_day_window( $teacher_timezone ) : null;
	// Read every scheduled class from today onward. The 30-day boundary is presentation-only;
	// it must never hide a real future class from the Teacher.
	$read = dzn_theme_platform_teacher_read_state( $day_window['today_start'] ?? null, null );
	if ( 'ok' !== $read['state'] ) { return dzn_theme_platform_teacher_state_model( $screen, in_array($read['state'], array('not_linked','onboarding_required'), true) ? (string)$read['state'] : 'error' ); }
	$data = is_array( $read['data'] ?? null ) ? $read['data'] : array();
	$teacher_read_health = array();
	$now = time();
	$all_lessons = (array) ( $data['lessons'] ?? array() );
	$booking_classes = array_values( array_filter( (array) ( $data['booking_classes'] ?? array() ), static fn( $row ) => is_array( $row ) && 'teacher_booking_class_v1' === ( $row['version'] ?? '' ) && 'confirmed' === ( $row['confirmation_state'] ?? '' ) ) );
	// A confirmed intro whose post-intro outcome is already recorded is closed. It is shown in the
	// recorded-outcome list, never again in the programme or the calendar.
	$intro_outcome_confirmation_ids = array();
	$post_intro_repository = '\\Delnavazan\\Platform\\Core\\Infrastructure\\Repository\\PostIntroRepository';
	if ( $booking_classes && in_array( $screen, array( 'home', 'classes' ), true ) && class_exists( $post_intro_repository ) ) {
		try {
			$intro_outcome_confirmation_ids = ( new $post_intro_repository() )->outcomeConfirmationIds(
				(int) ( $onboarding['teacher_id'] ?? 0 ),
				array_map( static fn( $row ) => (int) ( $row['confirmation_id'] ?? 0 ), $booking_classes )
			);
		} catch ( Throwable $e ) {
			$intro_outcome_confirmation_ids = array();
		}
	}
	$all_scheduled_classes = array_merge( $all_lessons, $booking_classes );
	if ( 'finance' === $screen ) {
		$finance = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\Read\\TeacherStatementReadService';
		$statements = array();
		$state = 'unavailable';
		if ( class_exists( $finance ) ) {
			try {
				$finance_resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
				$statements = ( null !== $finance_resolver ? new $finance( null, null, null, null, $finance_resolver ) : new $finance() )->ownStatements(); $state = $statements ? 'available' : 'empty'; } catch ( Throwable ) { $state = 'unavailable'; }
		}
		$summary = array();
		$summary_state = 'unavailable';
		$summary_class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\Read\\TeacherFinanceSummaryReadService';
		if ( class_exists( $summary_class ) ) {
			try {
				$summary_resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
				$summary = ( null !== $summary_resolver ? new $summary_class( $summary_resolver ) : new $summary_class() )->own( $teacher_timezone ); $summary_state = 'available'; } catch ( Throwable ) { $summary = array(); $summary_state = 'unavailable'; }
		}
		$induction_hub = dzn_theme_platform_teacher_induction_hub();
		return array(
			'available' => true, 'screen' => 'finance', 'source' => 'platform',
			'teacher' => array( 'first_name' => $teacher_first_name, 'full_name' => $teacher_name ), 'navigation' => $nav,
			'finance_state' => $state, 'statements' => $statements,
			'finance_summary' => $summary, 'finance_summary_state' => $summary_state,
			'tuition_allocations' => dzn_theme_platform_tuition_allocations( 'teacher' ),
			'induction' => $induction_hub,
			'induction_hub_url' => dzn_theme_platform_teacher_induction_url(),
			'induction_continue_url' => dzn_theme_platform_teacher_induction_url( (string) ( is_array( $induction_hub ) ? ( $induction_hub['next_module_id'] ?? '' ) : '' ) ),
			'teacher_timezone' => $teacher_timezone, 'teacher_calendar' => $teacher_calendar, 'teacher_locale' => $teacher_locale,
		);
	}
	if ( in_array( $screen, array( 'settings', 'finance' ), true ) ) {
		$month = wp_date( 'Y-m', $now, wp_timezone() );
		$year = wp_date( 'Y', $now, wp_timezone() );
		$month_lessons = array_filter( $all_scheduled_classes, static fn( $row ) => 0 === strpos( dzn_theme_platform_local_time( $row['starts_at_utc'] ?? '', 'Y-m' ), $month ) );
		$year_lessons = array_filter( $all_scheduled_classes, static fn( $row ) => dzn_theme_platform_local_time( $row['starts_at_utc'] ?? '', 'Y' ) === $year );
		$seconds = 0; foreach ( $month_lessons as $row ) { $a = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' ); $b = dzn_theme_platform_utc_timestamp( $row['ends_at_utc'] ?? '' ); if ( $a && $b && $b > $a ) { $seconds += $b - $a; } }
		$students = array_unique( array_filter( array_map( static fn( $row ) => (string) ( $row['student_display_reference'] ?? '' ), $all_scheduled_classes ) ) );
		$assigned = array_unique( array_filter( array_map( static fn( $row ) => is_array( $row ) ? (string) ( $row['student_display_reference'] ?? '' ) : '', (array) ( $data['assignments'] ?? array() ) ) ) );
		$upcoming_count = count( array_filter( $all_scheduled_classes, static fn( $row ) => ( dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' ) ?: 0 ) >= time() ) );
		$nav[0]['current'] = false;
		$availability_rules = array_values( array_filter( (array) ( $onboarding['availability_rules'] ?? array() ), static fn( $rule ) => is_array( $rule ) && in_array( (string) ( $rule['state'] ?? '' ), array( 'preferred', 'requestable' ), true ) ) );
		$teacher_catalogue = dzn_theme_platform_teacher_catalogue();
		$teacher_instrument_availability = dzn_theme_platform_teacher_instrument_availability( (int) ( $onboarding['teacher_id'] ?? 0 ), $teacher_catalogue );
		$teacher_display_availability = array();
		foreach ( $teacher_instrument_availability as $schedule ) foreach ( (array) ( $schedule['rules'] ?? array() ) as $rule ) $teacher_display_availability[] = $rule + array( 'state' => 'preferred', 'booked' => '' );
		$golden_bonus = dzn_theme_platform_teacher_golden_bonus( $teacher_timezone, $teacher_calendar, $teacher_locale );
		$availability_summary = array( 'weekly_minutes' => 0, 'golden_minutes' => 0, 'golden' => $golden_bonus );
		$summary_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAvailabilitySummary';
		if ( class_exists( $summary_class ) ) {
			try { $availability_summary = $summary_class::build( $availability_rules, $golden_bonus ); } catch ( Throwable ) {}
		}
		$availability_summary['weekly_minutes'] = dzn_theme_platform_teacher_unique_weekly_minutes( $teacher_instrument_availability );
		$coverage_clock = dzn_theme_platform_teacher_coverage_clock( (int) ( $onboarding['teacher_id'] ?? 0 ), (string) ( $onboarding['profile']['timezone'] ?? $teacher_timezone ), $teacher_calendar );
		$student_intake_minutes = dzn_theme_platform_teacher_week_intake_minutes( $all_scheduled_classes, $teacher_timezone );
		$availability_planner = dzn_theme_platform_teacher_availability_planner(
			(int) ( $onboarding['teacher_id'] ?? 0 ),
			$teacher_catalogue,
			$golden_bonus,
			$coverage_clock,
			$student_intake_minutes,
			(string) ( $onboarding['profile']['timezone_label'] ?? dzn_theme_platform_timezone_label( $teacher_timezone ) ),
			dzn_theme_platform_teacher_booked_bands( $all_scheduled_classes, $teacher_timezone )
		);
		$induction_hub = dzn_theme_platform_teacher_induction_hub();
		$onboarding_contact = \Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer::pair( (string) ( $onboarding['profile']['phone'] ?? '' ), (string) ( $onboarding['profile']['whatsapp_phone'] ?? '' ) );
		return array(
			'available' => true, 'screen' => $screen, 'source' => 'platform',
			'teacher' => array( 'first_name' => $teacher_first_name, 'full_name' => $teacher_name ), 'navigation' => $nav,
			'induction' => $induction_hub,
			'induction_hub_url' => dzn_theme_platform_teacher_induction_url(),
			'induction_continue_url' => dzn_theme_platform_teacher_induction_url( (string) ( is_array( $induction_hub ) ? ( $induction_hub['next_module_id'] ?? '' ) : '' ) ),
			'profile' => array( 'name' => (string) ( $onboarding['profile']['display_name'] ?? $identity['full_name'] ), 'persian_name' => (string) ( $onboarding['profile']['persian_name'] ?? '' ), 'english_name' => (string) ( $onboarding['profile']['english_name'] ?? '' ), 'email' => (string) ( $onboarding['profile']['email'] ?? $identity['email'] ), 'mobile' => $onboarding_contact['phone'], 'whatsapp_phone' => $onboarding_contact['whatsapp'], 'country_code' => (string) ( $onboarding['profile']['country_code'] ?? '' ), 'city' => (string) ( $onboarding['profile']['city'] ?? '' ), 'locale' => (string) ( $onboarding['profile']['locale'] ?? 'fa_IR' ), 'timezone' => (string) ( $onboarding['profile']['timezone'] ?? wp_timezone_string() ?: 'UTC' ), 'timezone_label' => dzn_theme_platform_timezone_label( (string) ( $onboarding['profile']['timezone'] ?? wp_timezone_string() ?: 'UTC' ) ), 'calendar' => in_array( (string) ( $onboarding['profile']['calendar_preference'] ?? '' ), array( 'auto', 'gregorian', 'persian' ), true ) ? (string) $onboarding['profile']['calendar_preference'] : 'auto' ),
			'profile_edit_action' => admin_url( 'admin-post.php?action=dzn_teacher_onboarding_profile' ),
			'golden_bonus' => (array) ( $availability_summary['golden'] ?? $golden_bonus ),
			'availability_summary' => $availability_summary,
			'availability_planner' => $availability_planner,
			'coverage_clock' => $coverage_clock,
			'google_state' => 'managed_centrally',
			'availability_available' => true,
			'availability' => $teacher_display_availability ?: array_map(static function($r){$days=[1=>'دوشنبه',2=>'سه‌شنبه',3=>'چهارشنبه',4=>'پنجشنبه',5=>'جمعه',6=>'شنبه',7=>'یکشنبه'];return ['id'=>(int)$r['id'],'day'=>$days[(int)$r['weekday']]??'','weekday'=>(int)$r['weekday'],'blocks'=>[substr((string)$r['local_start_time'],0,5).'–'.substr((string)$r['local_end_time'],0,5)],'start'=>substr((string)$r['local_start_time'],0,5),'end'=>substr((string)$r['local_end_time'],0,5),'state'=>(string)$r['state'],'booked'=>''];},$availability_rules),
			'availability_action_url' => admin_url('admin-post.php?action=dzn_teacher_availability_rule'),
			'availability_retire_url' => admin_url('admin-post.php?action=dzn_teacher_availability_retire'),
			'availability_retire_nonce' => wp_create_nonce('dzn_teacher_availability_retire'),
			'availability_nonce' => wp_create_nonce('dzn_teacher_availability_rule'),
			'exceptions' => array(), 'day_offs' => dzn_theme_platform_teacher_day_offs(), 'accepting_state' => dzn_theme_platform_teacher_accepting( (int) ( $onboarding['teacher_id'] ?? 0 ) ), 'payment_state' => 'unavailable', 'instruments' => $teacher_catalogue, 'instrument_availability' => $teacher_instrument_availability,
			'statistics' => array( 'active_students' => (string) ( $assigned ? count( $assigned ) : count( $students ) ), 'lessons_month' => (string) count( $month_lessons ), 'hours_month' => number_format_i18n( $seconds / HOUR_IN_SECONDS, 1 ), 'upcoming' => (string) $upcoming_count, 'year_total' => (string) count( $year_lessons ) ),
		);
	}
	// An active canonical class must remain reachable on its local calendar day; Today includes
	// completed, in-progress and upcoming rows, while Upcoming starts at tomorrow's local midnight.
	$today_rows = array();
	$upcoming_rows = array();
	$seen_rows = array();
	foreach ( $all_scheduled_classes as $row ) {
		if ( ! is_array( $row ) ) { continue; }
		$start = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' );
		if ( ! $start ) { continue; }
		$is_booking = 'teacher_booking_class_v1' === ( $row['version'] ?? '' );
		if ( null !== $day_window ) {
			// The bounded read already scopes these, but never let a stale projection leak a
			// previous-day or beyond-horizon class into either section.
			if ( $start < dzn_theme_platform_utc_timestamp( $day_window['today_start'] ) ) { continue; }
		}
		$dedupe = $is_booking ? 'booking:' . (string) ( $row['confirmation_uid'] ?? '' ) : 'lesson:' . (string) ( $row['lesson_uid'] ?? '' );
		if ( 'booking:' === $dedupe || 'lesson:' === $dedupe ) { $dedupe = 'instant:' . (string) $row['starts_at_utc'] . '|' . (string) ( $row['student_display_reference'] ?? '' ); }
		if ( isset( $seen_rows[ $dedupe ] ) ) { continue; }
		$seen_rows[ $dedupe ] = true;
		if ( null !== $day_window && $start < dzn_theme_platform_utc_timestamp( $day_window['today_end'] ) ) {
			$today_rows[] = $row;
		} elseif ( null !== $day_window ) {
			$upcoming_rows[] = $row;
		} else {
			$upcoming_rows[] = $row;
		}
	}
	usort( $today_rows, static fn( $a, $b ) => strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] ) );
	usort( $upcoming_rows, static fn( $a, $b ) => strcmp( (string) $a['starts_at_utc'], (string) $b['starts_at_utc'] ) );
	$classes = array();
	$calendar = array();
	$today_classes = array();
	$intro_classes = array();
	$next_classes = array();
	$past_classes = array();
	// The seven days after today (tomorrow through the following week). The boundary is built in
	// the Teacher's timezone so a DST change cannot move it off local midnight.
	$next_days_end = null;
	if ( null !== $day_window ) {
		try { $next_days_zone = new DateTimeZone( $teacher_timezone ); } catch ( Throwable $e ) { $next_days_zone = wp_timezone(); }
		$next_days_local = ( new DateTimeImmutable( (string) $day_window['tomorrow_start'], new DateTimeZone( 'UTC' ) ) )
			->setTimezone( $next_days_zone )->format( 'Y-m-d' );
		$next_days_end = ( new DateTimeImmutable( $next_days_local . ' 00:00:00', $next_days_zone ) )
			->modify( '+7 days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
	$class_rows = array_merge( $today_rows, $upcoming_rows );
	$golden_hour = array();
	$golden_hour_ids = array();
	foreach ( $class_rows as $golden_row ) {
		$golden_lesson_id = (int) ( $golden_row['lesson_id'] ?? 0 );
		if ( $golden_lesson_id > 0 ) { $golden_hour_ids[] = $golden_lesson_id; }
	}
	if ( $golden_hour_ids && class_exists( '\\Delnavazan\\Platform\\Core\\Application\\Finance\\GoldenHourPayService' ) ) {
		try {
			$golden_hour = ( new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService() )->forLessonIds( $golden_hour_ids, $teacher_timezone );
		} catch ( Throwable $e ) {
			$golden_hour = array();
		}
	}
	// The Teacher Portal card already has a sourced private-note slot. Populate it in one bounded
	// query so a note saved on the finish page is visible on the next class card as well.
	$previous_notes = array();
	$previous_notes_class = '\\Delnavazan\\Platform\\Core\\Infrastructure\\Repository\\TeacherLessonNoteRepository';
	if ( $golden_hour_ids && class_exists( $previous_notes_class ) ) {
		try {
			$previous_notes = ( new $previous_notes_class() )->previousNotesForLessons( (int) ( $onboarding['teacher_id'] ?? 0 ), array_values( array_unique( $golden_hour_ids ) ) );
		} catch ( Throwable $e ) {
			$previous_notes = array();
		}
	}
	foreach ( $class_rows as $index => $lesson ) {
		$start = dzn_theme_platform_utc_timestamp( $lesson['starts_at_utc'] ?? '' );
		$is_today_row = null !== $day_window && $start && $start < dzn_theme_platform_utc_timestamp( $day_window['today_end'] );
		$end = dzn_theme_platform_utc_timestamp( $lesson['ends_at_utc'] ?? '' );
		$is_booking = 'teacher_booking_class_v1' === ( $lesson['version'] ?? '' );
		$is_intro_class = $is_booking || 'intro' === (string) ( $lesson['lesson_kind'] ?? '' );
		if ( $is_booking && isset( $intro_outcome_confirmation_ids[ (int) ( $lesson['confirmation_id'] ?? 0 ) ] ) ) {
			// The intro outcome is recorded; the class is closed.
			continue;
		}
		$temporal = dzn_theme_platform_lesson_temporal_state( $lesson, $now );
		$soon = $start && $start - $now <= HOUR_IN_SECONDS;
		$ended = 'ended' === $temporal;
		$delivery_outcome = strtolower( trim( (string) ( $lesson['delivery_state_summary'] ?? 'not_recorded' ) ) );
		$attendance_summary = strtolower( trim( (string) ( $lesson['attendance_state_summary'] ?? 'not_recorded' ) ) );
		$presumed_completion = 'presumed_completed' === $delivery_outcome;
		$recorded_outcome = '' !== $delivery_outcome && ! in_array( $delivery_outcome, array( 'not_recorded', 'presumed_completed', 'review_required', 'pending_review', 'conflict', 'disputed' ), true );
		$lifecycle_completed = 'completed' === (string) ( $lesson['lifecycle_state'] ?? '' );
		// The canonical attendance/delivery read is authoritative. A lifecycle completion without
		// an explicit outcome is a presumed completion: it is history, but the Teacher can still
		// confirm the occurrence as delivered so Finance receives verified attendance.
		$completion_completed = array_key_exists( 'completion_completed', $lesson )
			? (bool) $lesson['completion_completed']
			: ( $recorded_outcome || ( $lifecycle_completed && ! $presumed_completion ) );
		$completion_claimed = array_key_exists( 'completion_claimed', $lesson ) ? (bool) $lesson['completion_claimed'] : false;
		$completion_review_pending = array_key_exists( 'completion_review_pending', $lesson )
			? (bool) $lesson['completion_review_pending']
			: in_array( $attendance_summary, array( 'review_required', 'pending_review', 'conflict', 'disputed', 'settlement_pending' ), true );
		$completion_available = array_key_exists( 'completion_available', $lesson )
			? (bool) $lesson['completion_available']
			: ( $ended
				&& ! $is_booking
				&& ( 'authorised' === (string) ( $lesson['lifecycle_state'] ?? '' ) || $presumed_completion )
				&& ! $completion_completed
				&& ! $completion_claimed
				&& ! $completion_review_pending
				&& ! $recorded_outcome
				&& '' !== (string) ( $lesson['schedule_version_uid'] ?? '' ) );
		// The completion form is only shown for an occurrence that has ended, is still open and
		// remains inside the bounded Teacher manual window.
		$manual_window_open = class_exists( '\\Delnavazan\\Platform\\Core\\Application\\ManualAttendanceWindowRule' )
			? \Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::open( (string) ( $lesson['ends_at_utc'] ?? '' ) )
			: false;
		$completion_available = $completion_available && $ended && ! $completion_completed && ! $completion_claimed && $manual_window_open;
		// The manual window can close before the Teacher confirms: that is still an ended occurrence
		// with no recorded outcome, so the row must explain why no form is available instead of
		// silently hiding the whole confirmation block.
		$completion_window_expired = $ended
			&& ! $is_booking
			&& ! $completion_completed
			&& ! $completion_claimed
			&& ! $completion_review_pending
			&& ! $recorded_outcome
			&& 'authorised' === (string) ( $lesson['lifecycle_state'] ?? '' )
			&& '' !== (string) ( $lesson['schedule_version_uid'] ?? '' )
			&& ! $manual_window_open;
		$completion_outcome_labels = array(
			'completed'              => 'برگزار شد',
			'delivered'              => 'برگزار شد',
			'cancelled'              => 'لغو شده',
			'no_show'                => 'حضور تأیید نشده',
			'student_no_show'        => 'غیبت هنرجو ثبت شده',
			'teacher_no_show'        => 'عدم برگزاری ثبت شده',
			'not_delivered'          => 'برگزار نشد',
			'review_required'        => 'در انتظار بررسی',
			'presumed_completed'     => 'پایان زمان‌بندی‌شده؛ حضور تأیید نشده',
		);
		$completion_outcome = $recorded_outcome ? ( $completion_outcome_labels[ $delivery_outcome ] ?? 'وضعیت برگزاری ثبت شده' ) : '';
		if ( '' === $completion_outcome && $lifecycle_completed ) { $completion_outcome = 'پایان‌یافته — گزارش برگزاری ثبت نشده'; }
		// Evidence behind the outcome: how much simultaneous Teacher/Student overlap Meet recorded,
		// so "attendance confirmed?" answers without opening another tool. Read-only and best-effort.
		$attendance_evidence = array();
		if ( $ended && class_exists( '\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAttendanceSummaryService' ) ) {
			try {
				$attendance_service = new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAttendanceSummaryService();
				$attendance_viewer = (int) ( $onboarding['teacher_id'] ?? 0 );
				$attendance_evidence = $is_booking
					? $attendance_service->forBookingConfirmation( (int) ( $lesson['confirmation_id'] ?? 0 ), $attendance_viewer )
					: $attendance_service->forLessonUid( (string) ( $lesson['lesson_uid'] ?? '' ), $attendance_viewer );
			} catch ( Throwable $e ) {
				$attendance_evidence = array();
			}
		}
		$completion_tone = in_array( $delivery_outcome, array( 'completed', 'delivered' ), true ) ? 'success' : ( $recorded_outcome ? 'warning' : 'muted' );
		$completion_message = trim( (string) ( $lesson['completion_message'] ?? '' ) );
		if ( '' === $completion_message ) {
			if ( $completion_completed ) {
				$completion_message = 'این کلاس تکمیل شده است و فرم گزارش برگزاری برای آن نمایش داده نمی‌شود.';
			} elseif ( $completion_claimed ) {
				$completion_message = 'گزارش برگزاری این کلاس ثبت شده و در انتظار بررسی مدیر است.';
			} elseif ( $completion_review_pending ) {
				$completion_message = 'این کلاس در انتظار بررسی حضور است؛ گزارش تازه‌ای ثبت نمی‌شود.';
			} elseif ( ! $ended ) {
				$completion_message = 'پس از پایان زمان کلاس می‌توانید برگزاری و حضور را تأیید کنید.';
			} elseif ( ! $manual_window_open && ! $recorded_outcome ) {
				$completion_message = 'مهلت ثبت دستی این کلاس (۷ روز پس از پایان) گذشته است؛ برای اصلاح با پشتیبانی تماس بگیرید.';
			} elseif ( 'authorised' !== (string) ( $lesson['lifecycle_state'] ?? '' ) || $is_booking ) {
				$completion_message = 'این کلاس در وضعیت قابل گزارش نیست.';
			} elseif ( $recorded_outcome ) {
				$completion_message = 'برای این کلاس پیش‌تر وضعیت برگزاری ثبت شده است.';
			} else {
				$completion_message = 'اگر کلاس برگزار شد، برگزاری و حضور را تأیید کنید.';
			}
		}
		$within_join = dzn_theme_platform_within_join_window( $start, $end, $now );
		$livekit_ready = dzn_theme_platform_livekit_available( 'teacher', $lesson, $is_booking, $within_join );
		$join_ready = $livekit_ready || dzn_theme_platform_meet_available( $lesson, $is_booking, $within_join );
		$classroom_message = dzn_theme_platform_livekit_message( $lesson, $is_booking, $within_join, $livekit_ready, $join_ready );
		$class_timezone = (string) ( $teacher_timezone ?: ( $lesson['schedule_timezone'] ?? 'UTC' ) );
		// Intro rows also carry the Student's own country and local time so the Teacher can reach
		// them at a sensible hour without another tool.
		$student_timezone = trim( (string) ( $lesson['student_timezone'] ?? '' ) );
		$student_local_time = '';
		if ( '' !== $student_timezone && $student_timezone !== $class_timezone ) {
			try {
				new DateTimeZone( $student_timezone );
				$student_local_time = dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $student_timezone, $teacher_calendar, $teacher_locale, 'date_time_short' );
			} catch ( Throwable $e ) {
				$student_local_time = '';
			}
		}
		$state = 'in_progress' === $temporal ? 'in_progress' : ( $ended ? 'ended' : ( $soon ? 'starting_soon' : ( 'replacement' === ( $lesson['lesson_kind'] ?? '' ) ? 'replacement' : ( 'intro' === ( $lesson['lesson_kind'] ?? '' ) ? 'intro' : 'upcoming' ) ) ) );
		$reference = trim( (string) ( $is_booking ? ( $lesson['confirmation_uid'] ?? '' ) : ( $lesson['reference_code'] ?? '' ) ) );
		if ( '' === $reference ) { $reference = trim( (string) ( $lesson['lesson_uid'] ?? '' ) ); }
		if ( '' === $reference ) { $reference = 'lesson-' . ( $index + 1 ); }
		$course_label = trim( (string) ( $lesson['instrument_name'] ?? '' ) );
		if ( '' === $course_label ) { $course_label = trim( (string) ( $lesson['course_name'] ?? '' ) ); }
		if ( '' === $course_label ) { $course_label = (string) ( $lesson['course_reference'] ?? '' ); }
		$student_label = trim( (string) ( $lesson['student_name'] ?? '' ) );
		if ( '' === $student_label ) { $student_label = trim( (string) ( $lesson['student_display_reference'] ?? '' ) ); }
		if ( '' === $student_label ) { $student_label = 'هنرجو'; }
		// Rescheduling is a Teacher-owned decision available for any authorised, undelivered
		// occurrence. The proposal still requires a future replacement instant and the Student's
		// acceptance; the portal no longer hides the action behind a notice window.
		$can_reschedule = ! $is_booking
			&& 'authorised' === (string) ( $lesson['lifecycle_state'] ?? '' )
			&& in_array( (string) ( $lesson['delivery_state_summary'] ?? 'not_recorded' ), array( '', 'not_recorded' ), true )
			&& ! $completion_completed
			&& ! $completion_claimed
			&& '' !== (string) ( $lesson['schedule_version_uid'] ?? '' );
		$can_intro_change = $is_booking
			&& 'confirmed' === (string) ( $lesson['confirmation_state'] ?? '' )
			&& $start && $now < $start;
		$status_label = 'پیش رو';
		if ( 'in_progress' === $temporal ) {
			$status_label = 'در حال برگزاری';
		} elseif ( $completion_completed ) {
			$status_label = $lifecycle_completed ? 'تکمیل‌شده' : ( '' !== $completion_outcome ? $completion_outcome : 'وضعیت برگزاری ثبت شده' );
		} elseif ( $completion_claimed ) {
			$status_label = 'گزارش ثبت شده — در انتظار بررسی';
		} elseif ( $completion_review_pending ) {
			$status_label = 'در انتظار بررسی حضور';
		} elseif ( $ended ) {
			$status_label = $is_booking ? 'پایان یافته' : 'پایان یافته — ثبت گزارش';
		} elseif ( $is_booking ) {
			$status_label = $soon ? 'تأیید شده و به‌زودی شروع می‌شود' : 'کلاس آشنایی تأیید شده';
		} elseif ( $soon ) {
			$status_label = 'به‌زودی شروع می‌شود';
		}
		$recording_fields = function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $lesson['lesson_uid'] ?? '' ) ) : array();
		$class = array(
			'ref' => $reference,
			'start_available' => $livekit_ready || $join_ready,
			'livekit_available' => $livekit_ready,
			'livekit_action_url' => dzn_theme_platform_livekit_action_url( 'teacher' ),
			'livekit_nonce' => dzn_theme_platform_livekit_nonce( 'teacher' ),
			'livekit_kind' => $is_booking ? 'booking' : 'lesson',
			'livekit_message' => $classroom_message,
			'meet_available' => $join_ready,
			'join_action_url' => admin_url( 'admin-post.php?action=' . ( $is_booking ? 'dzn_teacher_join_booking_class' : 'dzn_teacher_join_class' ) ),
			'join_nonce' => wp_create_nonce( $is_booking ? 'dzn_teacher_join_booking_class' : 'dzn_teacher_join_class' ),
			'confirmation_uid' => $is_booking ? (string) ( $lesson['confirmation_uid'] ?? '' ) : '',
			'confirmation_id' => $is_booking ? (int) ( $lesson['confirmation_id'] ?? 0 ) : 0,
			'confirmation_version' => $is_booking ? (int) ( $lesson['confirmation_version'] ?? 0 ) : 0,
			'join_message' => $classroom_message,
			'lesson_uid' => (string) ( $lesson['lesson_uid'] ?? '' ),
			'schedule_version_uid' => (string) ( $lesson['schedule_version_uid'] ?? '' ),
			'is_today' => $is_today_row,
			'details_available' => ! $is_booking && $is_today_row,
			'student_whatsapp' => (string) ( $lesson['student_whatsapp'] ?? $lesson['student_phone'] ?? '' ),
			'student_country_label' => dzn_theme_platform_country_label( (string) ( $lesson['student_country'] ?? '' ) ),
			'student_local_time' => $student_local_time,
			'student_timezone' => $student_timezone,
			'term_sequence' => (int) ( $lesson['term_sequence'] ?? 0 ),
			'term_label' => (int) ( $lesson['term_sequence'] ?? 0 ) > 0 ? 'ترم ' . dzn_theme_platform_persian_digits( (int) $lesson['term_sequence'] ) : '',
			'term_total' => (int) ( $lesson['term_lesson_total'] ?? 0 ),
			'term_completed' => (int) ( $lesson['term_lesson_completed'] ?? 0 ),
			'term_remaining' => (int) ( $lesson['term_lesson_remaining'] ?? 0 ),
			'term_progress_label' => (int) ( $lesson['term_lesson_total'] ?? 0 ) > 0
				? dzn_theme_platform_persian_digits( (int) ( $lesson['term_lesson_completed'] ?? 0 ) ) . ' از ' . dzn_theme_platform_persian_digits( (int) ( $lesson['term_lesson_total'] ?? 0 ) ) . ' جلسه · ' . dzn_theme_platform_persian_digits( (int) ( $lesson['term_lesson_remaining'] ?? 0 ) ) . ' جلسه باقی‌مانده'
				: '',
			// The live Term counters above belong to the current card only. A row that has already
			// moved to history reports its own place in the Term instead.
			'term_position_label' => dzn_theme_platform_term_position_label( (int) ( $lesson['canonical_sequence'] ?? ( $lesson['lesson_number'] ?? 0 ) ), (int) ( $lesson['term_lesson_total'] ?? 0 ) ),
			'lesson_number' => (int) ( $lesson['canonical_sequence'] ?? ( $lesson['lesson_number'] ?? 0 ) ),
			'completion_available' => $completion_available,
			'completion_window_expired' => $completion_window_expired,
			'completion_completed' => $completion_completed,
			'completion_claimed' => $completion_claimed,
			'completion_review_pending' => $completion_review_pending,
			'completion_message' => $completion_message,
			'completion_outcome' => $completion_outcome,
			'completion_tone' => $completion_tone,
			'attendance_evidence' => $attendance_evidence,
			'completion_action_url' => (string) ( $lesson['completion_action_url'] ?? '' ) ?: admin_url( 'admin-post.php?action=dzn_teacher_report_delivery' ),
			'completion_nonce' => (string) ( $lesson['completion_nonce'] ?? '' ) ?: wp_create_nonce( 'dzn_teacher_report_delivery' ),
			'reschedule_available' => $can_reschedule,
			'reschedule_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_propose_reschedule' ),
			'reschedule_nonce' => wp_create_nonce( 'dzn_teacher_propose_reschedule' ),
			'reschedule_timezone' => $class_timezone,
			'reschedule_calendar' => $teacher_calendar,
			'reschedule_locale' => $teacher_locale,
			'reschedule_current' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'datetime' ),
			'intro_change_available' => $can_intro_change,
			'intro_close_available' => $can_intro_change,
			'intro_cancel_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_cancel_intro' ),
			'intro_cancel_nonce' => wp_create_nonce( 'dzn_teacher_cancel_intro' ),
			'intro_reschedule_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_reschedule_intro' ),
			'intro_reschedule_nonce' => wp_create_nonce( 'dzn_teacher_reschedule_intro' ),
			'intro_timezone_options' => dzn_theme_platform_service_timezone_options(),
			'intro_calendar' => $teacher_calendar,
			'intro_locale' => $teacher_locale,
			'intro_local_date' => dzn_theme_platform_local_date_key( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone ),
			'delivery_issue_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_report_delivery_issue' ),
			'delivery_issue_nonce' => wp_create_nonce( 'dzn_teacher_report_delivery_issue' ),
			'delivery_recorded_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_report_delivery' ),
			'delivery_recorded_nonce' => wp_create_nonce( 'dzn_teacher_report_delivery' ),
			'student_summary' => $student_label . ' · ' . $course_label,
			'previous_private_note' => (string) ( $previous_notes[ (int) ( $lesson['lesson_id'] ?? 0 ) ] ?? '' ),
			'schedule_summary' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'datetime' ) . ' · ' . $class_timezone,
			'state' => $state,
			'temporal_state' => $temporal,
			'time' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'time' ),
			'date' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'weekday_month_day' ),
			'starts_at_utc' => (string) ( $lesson['starts_at_utc'] ?? '' ),
			'starts_at_iso' => dzn_theme_platform_iso_instant( (string) ( $lesson['starts_at_utc'] ?? '' ) ),
			'local_date' => dzn_theme_platform_local_date_key( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone ),
			'is_intro' => $is_intro_class,
			'timezone' => $class_timezone,
			'calendar_export_url' => dzn_theme_platform_calendar_export_url( 'teacher', $lesson ),
			'student' => $student_label,
			'course' => $course_label,
			'progress' => $is_booking ? 'کلاس آشنایی' : 'کلاس ترم',
			'status' => $status_label,
			'recording_uid' => (string) ( $recording_fields['recording_uid'] ?? '' ),
			'recording_available' => ! empty( $recording_fields['recording_available'] ),
			'recording_status_label' => (string) ( $recording_fields['recording_status_label'] ?? '' ),
			'recording_state' => (string) ( $recording_fields['recording_state'] ?? '' ),
		);
		// Replacement allowance is canonical Enrolment data. The teacher Lesson read does not
		// project it today, so only carry it when the read actually supplies it; never derive it.
		foreach ( array( 'replacement_available', 'replacement_remaining' ) as $replacement_key ) {
			if ( array_key_exists( $replacement_key, $lesson ) ) {
				$replacement_available = max( 0, (int) $lesson[ $replacement_key ] );
				$class['replacement_available'] = $replacement_available;
				$class['replacement_label'] = dzn_theme_platform_persian_digits( $replacement_available ) . ' جایگزین قابل استفاده';
				break;
			}
		}
		$golden = $golden_hour[ (int) ( $lesson['lesson_id'] ?? 0 ) ] ?? null;
		$golden_summary = '';
		if ( is_array( $golden ) ) {
			$class['golden_hour'] = $golden;
			$golden_percentage = rtrim( rtrim( number_format( ( (int) ( $golden['bonus_basis_points'] ?? 0 ) ) / 100, 2, '.', '' ), '0' ), '.' );
			$golden_eligible_minutes = (int) ( $golden['eligible_minutes'] ?? 0 );
			$golden_duration_minutes = (int) ( $golden['duration_minutes'] ?? 0 );
			if ( (int) ( $golden['bonus_basis_points'] ?? 0 ) > 0 ) {
				$golden_summary = 'ساعت طلایی · پاداش ' . dzn_theme_platform_persian_digits( $golden_percentage ) . '٪';
				if ( $golden_duration_minutes > 0 ) {
					$golden_summary .= ' · ' . dzn_theme_platform_persian_digits( $golden_eligible_minutes ) . ' از ' . dzn_theme_platform_persian_digits( $golden_duration_minutes ) . ' دقیقه';
				}
				if ( 'estimated' === (string) ( $golden['status'] ?? '' ) ) { $golden_summary .= ' · برآوردی'; }
			} elseif ( '' !== (string) ( $golden['review_reason'] ?? '' ) ) {
				$golden_summary = 'ساعت طلایی · نیازمند بررسی محدودهٔ خدمات';
			}
			$class['golden_hour_label'] = $golden_summary;
			$class['golden_hour_badge'] = (int) ( $golden['bonus_basis_points'] ?? 0 ) > 0 ? 'ساعت طلایی · پاداش ' . dzn_theme_platform_persian_digits( $golden_percentage ) . '٪' : ( '' !== $golden_summary ? 'ساعت طلایی' : '' );
			$class['golden_hour_eligible'] = (int) ( $golden['bonus_basis_points'] ?? 0 ) > 0;
			$class['golden_hour_window_display'] = (string) ( $golden['teacher_window_display'] ?? '' );
			$class['golden_hour_estimate_label'] = 'estimated' === ( $golden['status'] ?? '' ) ? 'estimated' : 'committed';
			$class['golden_hour_review_text'] = ( $golden['review_reason'] ?? null ) !== null ? 'پاداش ساعت طلایی نیازمند بررسی محدودهٔ خدمات است.' : '';
			$golden_bonus_display = '';
			if ( class_exists( '\\Delnavazan\\Platform\\Core\\Application\\Finance\\Pricing\\PricingMoney' ) ) {
				try {
					$golden_bonus_display = \Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney::format( (int) ( $golden['bonus_amount_minor'] ?? 0 ), (string) ( $golden['currency'] ?? '' ), true );
				} catch ( Throwable $e ) {
					$golden_bonus_display = '';
				}
			}
			$class['golden_hour_bonus_display'] = $golden_bonus_display;
			$class['golden_hour_percentage_display'] = $golden_percentage;
		}
		if ( function_exists( 'dzn_theme_teacher_portal_class_valid' ) && ! dzn_theme_teacher_portal_class_valid( $class ) ) {
			do_action( 'dzn_theme_teacher_portal_projection_invalid', 'class', $index, 'display_contract' );
		}
		// A cancelled occurrence is a scheduling fact, not a Today action. Keep it in the
		// collapsed history with its explicit state instead of rendering a dead class card.
		if ( 'cancelled' === (string) ( $lesson['lifecycle_state'] ?? '' ) ) {
			$past_classes[] = array(
				'ref' => $class['ref'], 'date' => $class['date'], 'time' => $class['time'],
				'student' => $class['student'], 'course' => $class['course'],
				'term_label' => $class['term_label'], 'term_progress_label' => $class['term_position_label'],
				'outcome' => 'لغو شده', 'tone' => 'muted', 'starts_at_utc' => $class['starts_at_utc'],
			);
			continue;
		}
		$classes[] = $class;
		$past_row = array(
			'ref' => $class['ref'],
			'date' => $class['date'],
			'time' => $class['time'],
			'student' => $class['student'],
			'course' => $class['course'],
			'term_label' => $class['term_label'],
			'term_progress_label' => $class['term_position_label'],
			'outcome' => '' !== $class['completion_outcome'] ? $class['completion_outcome'] : $class['status'],
			'tone' => $class['completion_tone'],
			'starts_at_utc' => $class['starts_at_utc'],
			'recording_uid' => $class['recording_uid'],
			'recording_available' => $class['recording_available'],
			'recording_status_label' => $class['recording_status_label'],
			'recording_state' => $class['recording_state'],
		);
		if ( $class['completion_completed'] ) {
			// A completed or recorded occurrence is history, never an actionable Today row.
			$past_classes[] = $past_row;
			continue;
		}
		if ( $completion_claimed && $ended ) {
			// A Teacher confirmation that is still awaiting review has already left the actionable
			// list: it is history with an explicit pending-review outcome.
			$past_classes[] = $past_row;
			continue;
		}
		if ( 'classes' === $screen && $is_intro_class ) {
			// Every intro class that has not been completed lives in its own top section,
			// regardless of the date, and is never repeated in Today or the next days.
			$intro_classes[] = $class;
		} elseif ( $is_today_row ) {
			$today_classes[] = $class;
		} elseif ( 'classes' === $screen && null !== $next_days_end && $start < dzn_theme_platform_utc_timestamp( $next_days_end ) ) {
			$next_classes[] = $class;
		}
		// Farther classes stay in the calendar projection only.
		$calendarRow = array(
			'day' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'weekday_month_day' ),
			'time' => dzn_theme_platform_calendar_time( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone, $teacher_calendar, $teacher_locale, 'time' ),
			'label' => $course_label . ' · ' . $student_label,
			'instrument' => $course_label,
			'student' => $student_label,
			'term_label' => $class['term_label'],
			'lesson_number' => (int) ( $lesson['canonical_sequence'] ?? ( $lesson['lesson_number'] ?? 0 ) ),
			'golden_hour_label' => $golden_summary,
			'golden_hour_eligible' => '' !== $golden_summary && (int) ( $golden['bonus_basis_points'] ?? 0 ) > 0,
			'state' => 'replacement' === ( $lesson['lesson_kind'] ?? '' ) ? 'replacement' : ( 'intro' === ( $lesson['lesson_kind'] ?? '' ) ? 'intro' : 'regular' ),
			'calendar_export_url' => dzn_theme_platform_calendar_export_url( 'teacher', $lesson ),
			// Machine date for the month grid; the Teacher's local calendar, never UTC.
			'date' => dzn_theme_platform_local_date_key( (string) ( $lesson['starts_at_utc'] ?? '' ), $class_timezone ),
			'is_intro' => $is_intro_class,
			'starts_at_utc' => (string) ( $lesson['starts_at_utc'] ?? '' ),
		);
		if ( function_exists( 'dzn_theme_teacher_portal_calendar_valid' ) && ! dzn_theme_teacher_portal_calendar_valid( $calendarRow ) ) {
			do_action( 'dzn_theme_teacher_portal_projection_invalid', 'calendar', $index, 'display_contract' );
		}
		$calendar[] = $calendarRow;
	}
	if ( 'classes' === $screen ) {
		// History is a separate, read-only canonical projection. It is included only when the
		// Lesson lifecycle is completed or the delivery read recorded a real outcome; elapsed time
		// on its own never marks a class as past.
		$history_seen = array();
		foreach ( $past_classes as $past_row_seen ) { $history_seen['ref:' . (string) $past_row_seen['ref']] = true; }
		$history_read = dzn_theme_platform_teacher_read_state();
		if ( 'ok' === (string) ( $history_read['state'] ?? '' ) ) {
			$history_outcome_labels = array(
				'completed' => 'برگزار شد', 'delivered' => 'برگزار شد', 'cancelled' => 'لغو شده',
				'no_show' => 'حضور تأیید نشده', 'student_no_show' => 'غیبت هنرجو ثبت شده',
				'teacher_no_show' => 'عدم برگزاری ثبت شده', 'not_delivered' => 'برگزار نشد',
				'review_required' => 'در انتظار بررسی', 'presumed_completed' => 'پایان زمان‌بندی‌شده؛ حضور تأیید نشده',
			);
			foreach ( (array) ( $history_read['data']['lessons'] ?? array() ) as $history_lesson ) {
				if ( ! is_array( $history_lesson ) ) { continue; }
				$history_outcome = strtolower( trim( (string) ( $history_lesson['delivery_state_summary'] ?? 'not_recorded' ) ) );
				$history_recorded = '' !== $history_outcome && ! in_array( $history_outcome, array( 'not_recorded', 'presumed_completed', 'review_required', 'pending_review', 'conflict', 'disputed' ), true );
				$history_lifecycle = (string) ( $history_lesson['lifecycle_state'] ?? '' );
				if ( 'completed' !== $history_lifecycle && ! $history_recorded ) { continue; }
				$history_ref = trim( (string) ( $history_lesson['reference_code'] ?? '' ) );
				if ( '' === $history_ref ) { $history_ref = trim( (string) ( $history_lesson['lesson_uid'] ?? '' ) ); }
				if ( '' === $history_ref || isset( $history_seen[ 'ref:' . $history_ref ] ) ) { continue; }
				$history_seen[ 'ref:' . $history_ref ] = true;
				$history_timezone = (string) ( $history_lesson['schedule_timezone'] ?? '' ) ?: $teacher_timezone;
				$history_student = trim( (string) ( $history_lesson['student_name'] ?? '' ) );
				if ( '' === $history_student ) { $history_student = trim( (string) ( $history_lesson['student_display_reference'] ?? '' ) ); }
				if ( '' === $history_student ) { $history_student = 'هنرجو'; }
				$history_course = trim( (string) ( $history_lesson['instrument_name'] ?? '' ) );
				if ( '' === $history_course ) { $history_course = trim( (string) ( $history_lesson['course_name'] ?? $history_lesson['course_reference'] ?? '' ) ); }
				// History is a snapshot of one occurrence, not the Term's live counters.
				$history_progress = dzn_theme_platform_term_position_label(
					(int) ( $history_lesson['canonical_sequence'] ?? 0 ),
					(int) ( $history_lesson['term_lesson_total'] ?? 0 )
				);
				$history_recording = function_exists( 'dzn_theme_recording_playback_fields' ) ? dzn_theme_recording_playback_fields( (string) ( $history_lesson['lesson_uid'] ?? '' ) ) : array();
				$past_classes[] = array(
					'ref' => $history_ref,
					'date' => dzn_theme_platform_calendar_time( (string) ( $history_lesson['starts_at_utc'] ?? '' ), $history_timezone, $teacher_calendar, $teacher_locale, 'weekday_month_day' ),
					'time' => dzn_theme_platform_calendar_time( (string) ( $history_lesson['starts_at_utc'] ?? '' ), $history_timezone, $teacher_calendar, $teacher_locale, 'time' ),
					'student' => $history_student,
					'course' => $history_course,
					'term_label' => (int) ( $history_lesson['term_sequence'] ?? 0 ) > 0 ? 'ترم ' . dzn_theme_platform_persian_digits( (int) $history_lesson['term_sequence'] ) : '',
					'term_progress_label' => $history_progress,
					'outcome' => 'completed' === $history_lifecycle
						? 'پایان‌یافته' . ( $history_recorded ? ' — ' . ( $history_outcome_labels[ $history_outcome ] ?? 'وضعیت برگزاری ثبت شده' ) : ' — گزارش برگزاری ثبت نشده' )
						: ( $history_outcome_labels[ $history_outcome ] ?? 'وضعیت برگزاری ثبت شده' ),
					'tone' => in_array( $history_outcome, array( 'completed', 'delivered' ), true ) ? 'success' : 'muted',
					'starts_at_utc' => (string) ( $history_lesson['starts_at_utc'] ?? '' ),
					'recording_uid' => (string) ( $history_recording['recording_uid'] ?? '' ),
					'recording_available' => ! empty( $history_recording['recording_available'] ),
					'recording_status_label' => (string) ( $history_recording['recording_status_label'] ?? '' ),
					'recording_state' => (string) ( $history_recording['recording_state'] ?? '' ),
				);
			}
		}
		usort( $past_classes, static fn( $a, $b ) => strcmp( (string) ( $b['starts_at_utc'] ?? '' ), (string) ( $a['starts_at_utc'] ?? '' ) ) );
		$past_classes = array_slice( $past_classes, 0, 30 );
	}
	$teacherZone=new DateTimeZone((string)($onboarding['profile']['timezone']??'UTC'));$month=(new DateTimeImmutable('now',$teacherZone))->format('Y-m');$monthRows=array_filter($all_scheduled_classes,static function($row)use($teacherZone,$month){$at=new DateTimeImmutable((string)$row['starts_at_utc'],new DateTimeZone('UTC'));return $at->setTimezone($teacherZone)->format('Y-m')===$month;});$seconds=0;foreach($monthRows as$row){$a=dzn_theme_platform_utc_timestamp($row['starts_at_utc']??'');$b=dzn_theme_platform_utc_timestamp($row['ends_at_utc']??'');if($a&&$b&&$b>$a)$seconds+=$b-$a;}$studentNames=array_unique(array_filter(array_map(static fn($row)=>(string)($row['student_name']??$row['student_display_reference']??''),$all_scheduled_classes)));
	$bookingAttention=array_map(static function($request)use($teacher_timezone,$teacher_calendar,$teacher_locale){
		$teacherTime=dzn_theme_platform_calendar_time((string)$request->starts_at_utc,$teacher_timezone,$teacher_calendar,$teacher_locale,'datetime');
		$deadlineUtc=(string)($request->response_deadline_utc??$request->response_deadline_at??'');
		$deadline=dzn_theme_platform_calendar_time($deadlineUtc,$teacher_timezone,$teacher_calendar,$teacher_locale,'datetime');
		$remainingSeconds=''!==$deadlineUtc?max(0,(int)((dzn_theme_platform_utc_timestamp($deadlineUtc)?:time())-time())):0;
		$remaining=max(0,(int)ceil($remainingSeconds/60));
		$remainingText=dzn_theme_platform_persian_digits((int)floor($remaining/60)).' ساعت و '.dzn_theme_platform_persian_digits($remaining%60).' دقیقه';
		$preferenceModels=dzn_theme_platform_teacher_preference_models($request,$teacher_timezone,$teacher_calendar,$teacher_locale);
		$student=trim((string)($request->full_name??''));
		$instrument=trim((string)($request->instrument_name??$request->course_name??''));
		$country=dzn_theme_platform_country_label((string)($request->request_country??''));
		return array(
			'ref'=>(string)$request->delivery_uid,'action_available'=>true,'authoritative_request'=>true,'state'=>'intro_request',
			'title'=>'درخواست جدید کلاس آشنایی',
			'context'=>trim($student.(''!==$instrument?' · '.$instrument:'').(''!==$country?' · '.$country:'')),
			'student'=>$student,'student_name'=>$student,'instrument'=>$instrument,'country'=>$country,'country_label'=>$country,
			'message'=>'این درخواست در انتظار پاسخ شماست. اگر هیچ‌یک از زمان‌های پیشنهادی مناسب نیست، دلیل رد را ثبت کنید.',
			'due'=>'در انتظار پاسخ شما',
			'response_deadline_utc'=>$deadlineUtc,
			'response_deadline_iso'=>''!==$deadlineUtc?dzn_theme_platform_iso_instant($deadlineUtc):'',
			'response_remaining_seconds'=>$remainingSeconds,
			'response_remaining_label'=>$remainingSeconds>0?dzn_theme_platform_teacher_response_remaining_label($remainingSeconds):'مهلت پاسخ گذشته است',
			'response_expired'=>$remainingSeconds<=0,
			'response_deadline_label'=>$deadline,
			'deadline_sentence'=>''!==$deadlineUtc?dzn_theme_platform_teacher_deadline_sentence($deadlineUtc,$teacher_timezone,$teacher_calendar,$teacher_locale):'',
			'primary'=>'تأیید درخواست','secondary'=>'رد درخواست',
			'response_action_url'=>admin_url('admin-post.php?action=dzn_teacher_booking_response'),'response_nonce'=>wp_create_nonce('dzn_teacher_booking_response'),'delivery_uid'=>(string)$request->delivery_uid,
			'requested_preferences'=>$preferenceModels,'offered_time_id'=>(int)($request->requested_time_id??0),
			'decline_action_url'=>admin_url('admin-post.php?action=dzn_teacher_booking_response'),'decline_nonce'=>wp_create_nonce('dzn_teacher_booking_response'),
		);
	}, dzn_theme_platform_teacher_optional_read( 'teacher_booking_requests', static function (): array {
		return ( new \Delnavazan\Platform\Core\Application\BookingTeacherDeliveryService() )->ownPending();
	}, $teacher_read_health ) );
	// Unmatched requests never entered the Teacher's inbox through allocation. They are offered
	// only for the Teacher's exact eligible course and state plainly that the Student preferences
	// are outside declared availability; occupancy still remains a hard acceptance constraint.
	$openRequestAttention = array_values( array_filter( array_map( static function ( $request ) use ( $teacher_timezone, $teacher_calendar, $teacher_locale ) {
		if ( ! is_object( $request ) && ! is_array( $request ) ) { return null; }
		$request = (object) $request;
		$request_uid = trim( (string) ( $request->request_uid ?? '' ) );
		if ( '' === $request_uid ) { return null; }
		$preferences = dzn_theme_platform_teacher_preference_models( $request, $teacher_timezone, $teacher_calendar, $teacher_locale, true );
		if ( ! $preferences ) { return null; }
		$instrument = trim( (string) ( $request->instrument_name ?? $request->course_name ?? '' ) );
		$student = trim( (string) ( $request->full_name ?? '' ) );
		$country = dzn_theme_platform_country_label( (string) ( $request->request_country ?? '' ) );
		return array(
			'ref' => 'open-' . $request_uid,
			'action_available' => true,
			'authoritative_request' => true,
			'state' => 'intro_open_request',
			'title' => 'درخواست جدید کلاس آشنایی',
			'student' => $student,
			'student_name' => $student,
			'instrument' => $instrument,
			'country' => $country,
			'country_label' => $country,
			'request_date_label' => ! empty( $request->created_at ) ? dzn_theme_platform_calendar_time( (string) $request->created_at, $teacher_timezone, $teacher_calendar, $teacher_locale, 'date' ) : '',
			'context' => trim( $student . ( '' !== $instrument ? ' · ' . $instrument : '' ) . ( '' !== $country ? ' · ' . $country : '' ) ),
			'message' => 'این فرصت هنوز به مدرسی واگذار نشده است. با انتخاب یکی از زمان‌های پیشنهادی و تأیید، مسئولیت برگزاری آن زمان را می‌پذیرید.',
			'due' => 'فرصت آزاد · بدون مدرس',
			'primary' => 'تأیید درخواست',
			'secondary' => 'رد درخواست',
			'request_uid' => $request_uid,
			'requested_preferences' => $preferences,
			'claim_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_booking_claim' ),
			'claim_nonce' => wp_create_nonce( 'dzn_teacher_booking_claim' ),
			'decline_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_booking_claim' ),
			'decline_nonce' => wp_create_nonce( 'dzn_teacher_booking_claim' ),
			'opportunity' => true,
		);
	}, dzn_theme_platform_teacher_optional_read( 'teacher_open_requests', static function (): array {
		return ( new \Delnavazan\Platform\Core\Application\TeacherOpenBookingRequestReadService() )->own();
	}, $teacher_read_health ) ) ) );
	// Accepted bookings stay visible while Calendar/Meet provisioning is pending or failed. The
	// confirmation is durable proof of acceptance, so these cards never offer Accept or a broken Join.
	$provisioningAttention = array_values( array_filter( array_map( static function( $row ) use ( $teacher_timezone, $teacher_calendar, $teacher_locale ) {
		if ( ! is_array( $row ) || 'teacher_booking_provisioning_v1' !== ( $row['version'] ?? '' ) ) { return null; }
		$confirmation_uid = trim( (string) ( $row['confirmation_uid'] ?? '' ) );
		if ( '' === $confirmation_uid || 'accepted' !== ( $row['acceptance_state'] ?? '' ) ) { return null; }
		$student = trim( (string) ( $row['student_name'] ?? '' ) );
		$instrument = trim( (string) ( $row['instrument_name'] ?? $row['course_reference'] ?? '' ) );
		if ( '' === $student ) { return null; }
		$timezone = (string) ( $row['schedule_timezone'] ?? $teacher_timezone );
		try { $when = dzn_theme_platform_calendar_time( (string) ( $row['starts_at_utc'] ?? '' ), $timezone, $teacher_calendar, $teacher_locale, 'datetime' ); }
		catch ( Throwable ) { return null; }
		$state = (string) ( $row['provisioning_state'] ?? 'provisioning' );
		$failed = 'failed' === $state;
		$message = $failed
			? 'درخواست شما پذیرفته شده است. آماده‌سازی کلاس با مشکل مواجه شده و در حال پیگیری است. نیازی به تأیید مجدد نیست.'
			: ( 'payment_pending' === $state
				? 'درخواست شما پذیرفته شده است. پس از پرداخت هنرجو، کلاس Google Meet ساخته و پیوند آن در همین پرتال نمایش داده می‌شود.'
				: 'درخواست شما پذیرفته شده است. ساخت کلاس Google Meet در حال انجام است و نیازی به تأیید دوباره نیست.' );
		return array(
			'ref' => 'provisioning-' . $confirmation_uid,
			'action_available' => true,
			'authoritative_request' => false,
			'state' => 'booking_provisioning',
			'title' => $failed ? 'درخواست شما پذیرفته شده است' : 'درخواست شما پذیرفته شده و کلاس در حال آماده‌سازی است',
			'context' => trim( $student . ( '' !== $instrument ? ' · ' . $instrument : '' ) ),
			'message' => $message . ' زمان قطعی کلاس: ' . $when . ' به وقت ' . $timezone . '.',
			'due' => $failed ? 'ساخت کلاس ناموفق — در حال پیگیری' : ( 'payment_pending' === $state ? 'در انتظار پرداخت هنرجو' : 'در حال ساخت کلاس' ),
			'primary' => 'مشاهدهٔ وضعیت',
			'provisioning_state' => $state,
			'failure_reason_code' => (string) ( $row['failure_reason_code'] ?? '' ),
		);
	}, (array) ( $data['booking_provisioning'] ?? array() ) ) ) );
	$absenceAttention = array();
	$teacher_read_health['teacher_absence'] = array( 'state' => 'ok' );
	$absence_read_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherAbsenceAttentionReadService';
	if ( ! class_exists( $absence_read_class ) ) {
		$teacher_read_health['teacher_absence'] = dzn_theme_platform_portal_failed_read( 'teacher_absence', new RuntimeException( 'portal_read_service_missing' ) );
	}
	if ( class_exists( $absence_read_class ) ) {
		try {
			$absence_resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
			foreach ( ( null !== $absence_resolver ? new $absence_read_class( $absence_resolver ) : new $absence_read_class() )->own() as $absence_row ) {
				if ( ! is_array( $absence_row ) ) { continue; }
				$occurrence = (string) ( $absence_row['occurrence_start_utc'] ?? '' );
				$is_future = (bool) ( dzn_theme_platform_utc_timestamp( (string) ( $absence_row['current_start_utc'] ?? $occurrence ) ) > time() );
				$request_kind = (string) ( $absence_row['request_kind'] ?? ( $is_future ? 'reschedule' : 'replacement' ) );
				$current_time = (string) ( $absence_row['current_start_utc'] ?? $occurrence );
				$can_reschedule = ! empty( $absence_row['can_request'] )
					&& '' !== (string) ( $absence_row['lesson_uid'] ?? '' )
					&& '' !== (string) ( $absence_row['schedule_version_uid'] ?? '' );
				$when = dzn_theme_platform_calendar_time( $current_time, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' );
				$message = 'replacement' === $request_kind
					? 'هنرجو اعلام کرده جلسهٔ ' . dzn_theme_platform_calendar_time( $occurrence, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ) . ' را از دست داده است. زمان جلسهٔ جبرانی را پیشنهاد دهید؛ پس از پذیرش هنرجو، جلسهٔ جبرانی قطعی و در تقویم ثبت می‌شود. جلسهٔ اصلی و شاهد غیبت حفظ می‌شوند.'
					: 'هنرجو برای جلسهٔ ' . $when . ' اطلاع غیبت ثبت کرده است. زمان تازه را پیشنهاد دهید؛ پس از پذیرش هنرجو، زمان همین جلسه به‌روز می‌شود.';
				if ( ! $can_reschedule ) { $message .= ' این مورد نیازمند بررسی مدیر آموزشگاه است و از پرتال مدرس قابل تغییر نیست.'; }
				$absenceAttention[] = array(
					'ref' => 'absence-' . (int) ( $absence_row['case_id'] ?? 0 ),
					'action_available' => true,
					'authoritative_request' => false,
					'state' => 'student_absence',
					'title' => 'اطلاع غیبت هنرجو',
					'context' => trim( (string) ( $absence_row['student'] ?? '' ) . ( '' !== (string) ( $absence_row['course'] ?? '' ) ? ' · ' . (string) $absence_row['course'] : '' ) ),
					'message' => $message,
					'due' => 'replacement' === $request_kind ? 'ثبت جلسهٔ جبرانی' : 'هماهنگی برای زمان جایگزین',
					'primary' => 'تغییر زمان / جلسهٔ جبرانی',
					'request_kind' => $request_kind,
					'lesson_uid' => (string) ( $absence_row['lesson_uid'] ?? '' ),
					'schedule_version_uid' => (string) ( $absence_row['schedule_version_uid'] ?? '' ),
					'reschedule_available' => $can_reschedule,
					'reschedule_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_propose_reschedule' ),
					'reschedule_nonce' => wp_create_nonce( 'dzn_teacher_propose_reschedule' ),
					'reschedule_timezone' => $teacher_timezone,
					'reschedule_calendar' => $teacher_calendar,
					'reschedule_locale' => $teacher_locale,
					'reschedule_current' => dzn_theme_platform_calendar_time( $current_time, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ),
				);
			}
		} catch ( Throwable $e ) {
			$teacher_read_health['teacher_absence'] = dzn_theme_platform_portal_failed_read( 'teacher_absence', $e );
			// Preserve already validated, teacher-owned rows; warn that this section is incomplete.
		}
	}
	$pendingAttention = array();
	$teacher_read_health['teacher_reschedule_pending'] = array( 'state' => 'ok' );
	$teacher_read_health['teacher_reschedule_declined'] = array( 'state' => 'ok' );
	$reschedule_read_class = '\\Delnavazan\\Platform\\Core\\Application\\TeacherRescheduleAttentionReadService';
	if ( ! class_exists( $reschedule_read_class ) ) {
		$failure = dzn_theme_platform_portal_failed_read( 'teacher_reschedule', new RuntimeException( 'portal_read_service_missing' ) );
		$teacher_read_health['teacher_reschedule_pending'] = $failure;
		$teacher_read_health['teacher_reschedule_declined'] = $failure;
	}
	if ( class_exists( $reschedule_read_class ) ) {
		try {
			$reschedule_resolver = function_exists( 'dzn_theme_support_view_resolver' ) ? dzn_theme_support_view_resolver() : null;
			foreach ( ( null !== $reschedule_resolver ? new $reschedule_read_class( $reschedule_resolver ) : new $reschedule_read_class() )->ownPending() as $pending ) {
				if ( ! is_array( $pending ) ) { continue; }
				$proposed_when = dzn_theme_platform_calendar_time( (string) ( $pending['proposed_starts_at_utc'] ?? '' ), $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' );
				$kind = (string) ( $pending['request_kind'] ?? 'reschedule' );
				$pendingAttention[] = array(
					'ref' => 'pending-' . (int) ( $pending['proposal_id'] ?? 0 ),
					'action_available' => true,
					'authoritative_request' => false,
					'state' => 'reschedule_pending',
					'title' => 'در انتظار پاسخ هنرجو',
					'context' => trim( (string) ( $pending['student'] ?? '' ) . ( '' !== (string) ( $pending['course'] ?? '' ) ? ' · ' . (string) $pending['course'] : '' ) ),
					'message' => ( 'replacement' === $kind ? 'پیشنهاد جلسهٔ جبرانی در ' : 'پیشنهاد تغییر زمان در ' ) . $proposed_when . ' برای هنرجو ارسال شد و در انتظار پذیرش یا رد اوست. تا پاسخ هنرجو زمان تازه‌ای ارسال نکنید.',
					'due' => 'در انتظار پاسخ هنرجو',
					'primary' => 'در انتظار پاسخ هنرجو',
					'request_kind' => $kind,
					'lesson_uid' => (string) ( $pending['lesson_uid'] ?? '' ),
					'schedule_version_uid' => (string) ( $pending['schedule_version_uid'] ?? '' ),
					'reschedule_available' => false,
					'reschedule_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_propose_reschedule' ),
					'reschedule_nonce' => wp_create_nonce( 'dzn_teacher_propose_reschedule' ),
					'reschedule_timezone' => $teacher_timezone,
					'reschedule_calendar' => $teacher_calendar,
					'reschedule_locale' => $teacher_locale,
					'reschedule_current' => dzn_theme_platform_calendar_time( (string) ( $pending['current_start_utc'] ?? '' ), $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ),
				);
			}
		} catch ( Throwable $e ) {
			$teacher_read_health['teacher_reschedule_pending'] = dzn_theme_platform_portal_failed_read( 'teacher_reschedule_pending', $e );
			// Preserve already validated, teacher-owned rows; warn that this section is incomplete.
		}
	}
	$rescheduleAttention = array();
	if ( class_exists( $reschedule_read_class ) ) {
		try {
			foreach ( ( new $reschedule_read_class() )->own() as $declined ) {
				if ( ! is_array( $declined ) ) { continue; }
				$proposed_when = dzn_theme_platform_calendar_time( (string) ( $declined['proposed_starts_at_utc'] ?? '' ), $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' );
				$detail = dzn_theme_platform_teacher_reschedule_attention_copy( $declined, $proposed_when );
				$request_kind = (string) $detail['request_kind'];
				$escalated = ! empty( $detail['escalated'] );
				$failed = ! empty( $detail['failed'] );
				$expired = ! empty( $detail['expired'] );
				$can_reschedule = ! empty( $detail['retryable'] )
					&& in_array( (string) ( $declined['lifecycle_state'] ?? '' ), array( 'authorised', 'completed' ), true )
					&& empty( $declined['has_outcome'] )
					&& '' !== (string) ( $declined['lesson_uid'] ?? '' )
					&& '' !== (string) ( $declined['schedule_version_uid'] ?? '' );
				$rescheduleAttention[] = array(
					'ref' => 'declined-' . (int) ( $declined['proposal_id'] ?? 0 ),
					'action_available' => true,
					'authoritative_request' => false,
					'state' => 'reschedule_declined',
					'title' => $expired ? 'مهلت پیشنهاد زمان تمام شد' : ( $failed ? 'پیشنهاد زمان بسته شد' : 'زمان پیشنهادی رد شد' ),
					'context' => trim( (string) ( $declined['student'] ?? '' ) . ( '' !== (string) ( $declined['course'] ?? '' ) ? ' · ' . (string) $declined['course'] : '' ) ),
					'message' => (string) $detail['message'],
					'due' => (string) $detail['due'],
					'primary' => (string) $detail['primary'],
					'request_kind' => $request_kind,
					'lesson_uid' => (string) ( $declined['lesson_uid'] ?? '' ),
					'schedule_version_uid' => (string) ( $declined['schedule_version_uid'] ?? '' ),
					'reschedule_available' => $can_reschedule,
					'reschedule_action_url' => admin_url( 'admin-post.php?action=dzn_teacher_propose_reschedule' ),
					'reschedule_nonce' => wp_create_nonce( 'dzn_teacher_propose_reschedule' ),
					'reschedule_timezone' => $teacher_timezone,
					'reschedule_calendar' => $teacher_calendar,
					'reschedule_locale' => $teacher_locale,
					'reschedule_current' => dzn_theme_platform_calendar_time( (string) ( $declined['current_start_utc'] ?? '' ), $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ),
				);
			}
		} catch ( Throwable $e ) {
			$teacher_read_health['teacher_reschedule_declined'] = dzn_theme_platform_portal_failed_read( 'teacher_reschedule_declined', $e );
			// Preserve already validated, teacher-owned rows; warn that this section is incomplete.
		}
	}
	$bookingAttention = array_merge( $pendingAttention, $rescheduleAttention, $absenceAttention, $provisioningAttention, $bookingAttention );
	$upcoming_count = count( array_filter( $upcoming_rows, static function( $row ) use ( $now ) {
		$start = dzn_theme_platform_utc_timestamp( $row['starts_at_utc'] ?? '' );
		return $start && $start >= $now;
	} ) );
	$post_intro_outcomes = array();
	$post_intro_recorded = array();
	$teacher_read_health['teacher_post_intro_outcomes'] = array( 'state' => 'ok' );
	try {
		$outcome_rows = ( new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository() )->pendingOutcomeConfirmationsForTeacher( (int) ( $onboarding['teacher_id'] ?? 0 ) );
		foreach ( $outcome_rows as $outcome_row ) {
			$post_intro_outcomes[] = array(
				'confirmation_uid' => (string) $outcome_row->confirmation_uid,
				'student' => (string) $outcome_row->student_name,
				'course' => (string) $outcome_row->course_name,
				'when' => dzn_theme_platform_calendar_time( (string) $outcome_row->starts_at_utc, (string) $outcome_row->schedule_timezone, $teacher_calendar, $teacher_locale, 'datetime' ) . '–' . dzn_theme_platform_calendar_time( (string) $outcome_row->ends_at_utc, (string) $outcome_row->schedule_timezone, $teacher_calendar, $teacher_locale, 'time' ),
				'timezone' => (string) $outcome_row->schedule_timezone,
				'action_url' => admin_url( 'admin-post.php?action=dzn_post_intro_outcome' ),
				'nonce' => wp_create_nonce( 'dzn_post_intro_outcome' ),
			);
		}
		$recorded_rows = ( new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository() )->recentRecordedOutcomesForTeacher( (int) ( $onboarding['teacher_id'] ?? 0 ) );
		$outcome_labels = array( 'delivered' => 'برگزار شد', 'student_no_show' => 'هنرجو حاضر نشد', 'teacher_cancelled' => 'مدرس لغو کرد', 'student_cancelled' => 'هنرجو لغو کرد' );
		$source_labels = array( 'provider_evidence' => 'ثبت خودکار از شواهد Google Meet', 'teacher_portal' => 'ثبت توسط مدرس', 'admin' => 'ثبت توسط مدیر' );
		foreach ( $recorded_rows as $recorded_row ) {
			$post_intro_recorded[] = array(
				'student' => (string) $recorded_row->student_name,
				'course' => (string) $recorded_row->course_name,
				'when' => dzn_theme_platform_calendar_time( (string) $recorded_row->starts_at_utc, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ) . '–' . dzn_theme_platform_calendar_time( (string) $recorded_row->ends_at_utc, $teacher_timezone, $teacher_calendar, $teacher_locale, 'time' ),
				'outcome' => (string) ( $outcome_labels[ (string) $recorded_row->outcome ] ?? 'ثبت شد' ),
				'source' => (string) ( $source_labels[ (string) $recorded_row->source ] ?? (string) $recorded_row->source ),
				'source_key' => (string) $recorded_row->source,
				'recorded_at' => dzn_theme_platform_calendar_time( (string) $recorded_row->recorded_at, $teacher_timezone, $teacher_calendar, $teacher_locale, 'datetime' ),
			);
		}
	} catch ( \Throwable $e ) {
		$teacher_read_health['teacher_post_intro_outcomes'] = dzn_theme_platform_portal_failed_read( 'teacher_post_intro_outcomes', $e );
		// Preserve already validated, teacher-owned confirmations for this request.
	}
	$teacher_inbox = dzn_theme_platform_notification_model( $teacher_timezone, $teacher_calendar, $teacher_locale, 'teacher' );
	$induction_hub = dzn_theme_platform_teacher_induction_hub();
	$teacher_announcement = array('state' => 'none');
	if (function_exists('dzn_theme_configuration_announcement')) { $configured_teacher_announcement = dzn_theme_configuration_announcement('teacher'); if (is_array($configured_teacher_announcement)) $teacher_announcement = $configured_teacher_announcement; }
	return array(
		'available' => true,
		'screen' => $screen,
		'source' => 'platform',
		'teacher' => array( 'first_name' => $teacher_first_name, 'full_name' => $teacher_name ),
		'navigation' => $nav,
		'induction' => $induction_hub,
		'induction_hub_url' => dzn_theme_platform_teacher_induction_url(),
		'induction_continue_url' => dzn_theme_platform_teacher_induction_url( (string) ( is_array( $induction_hub ) ? ( $induction_hub['next_module_id'] ?? '' ) : '' ) ),
		'notifications' => $teacher_inbox['items'],
		'notifications_available' => $teacher_inbox['available'],
		'notification_unread_count' => $teacher_inbox['unread'],
		'notification_actions' => $teacher_inbox['actions'],
		'announcement' => $teacher_announcement,
		'attention' => $bookingAttention,
		'owner_followups' => ( 'followups' === $screen && $is_followup_operator ) ? dzn_theme_platform_owner_followups_data() : array(),
		'open_requests' => $openRequestAttention,
		'booking_provisioning' => (array) ( $data['booking_provisioning'] ?? array() ),
		'god_mode_test_classes' => (array) ( $data['god_mode_test_classes'] ?? array() ),
		'post_intro_outcomes' => $post_intro_outcomes,
		'post_intro_recorded_outcomes' => $post_intro_recorded,
		'read_health' => $teacher_read_health,
		'statistics' => array('active_students'=>(string)count($studentNames),'upcoming'=>(string)$upcoming_count,'lessons_month'=>(string)count($monthRows),'hours_month'=>number_format_i18n($seconds/HOUR_IN_SECONDS,1)),
		'classes' => $classes,
		'today_classes' => $today_classes,
		'intro_classes' => $intro_classes,
		'next_classes' => $next_classes,
		'past_classes' => $past_classes,
		'today_count' => count( $today_rows ),
		'upcoming_count' => count( $upcoming_rows ),
		'calendar' => $calendar,
		'teacher_timezone' => $teacher_timezone,
		'teacher_calendar' => $teacher_calendar,
		'teacher_locale' => $teacher_locale,
		'recording_terms' => dzn_theme_platform_teacher_recording_terms( 'settings' ),
	);
}

function dzn_theme_platform_teacher_catalogue() {
	$class = '\\Delnavazan\\Platform\\Core\\Application\\TeachingEligibilityService';
	if ( ! class_exists( $class ) ) { return array(); }
	try { return ( new $class() )->ownCourseCatalogue(); } catch ( Throwable ) { return array(); }
}

function dzn_theme_platform_teacher_accepting( $teacher_id ) {
	$class = '\\Delnavazan\\Platform\\Core\\Infrastructure\\Repository\\TeacherAvailabilityRepository';
	if ( $teacher_id < 1 || ! class_exists( $class ) ) { return null; }
	try { return ( new $class() )->acceptingFor( $teacher_id ); } catch ( Throwable ) { return null; }
}
add_filter( 'dzn_theme_teacher_portal_view_model', function( $model, $screen ) {
	return $model ?? dzn_theme_platform_teacher_model( $screen );
}, 10, 2 );
