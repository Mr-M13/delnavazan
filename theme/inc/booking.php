<?php
/**
 * Public booking request experience. Platform remains the data and workflow authority.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function dzn_theme_booking_intake_suspended(): bool {
    $class = '\Delnavazan\Platform\Core\Application\EmergencySuspensionService';
    if ( ! class_exists( $class ) ) { return false; }
    try { return (bool) $class::intakePaused(); } catch ( Throwable $e ) { return true; }
}

function dzn_theme_booking_options(): array {
    static $options = null;
    if ( is_array( $options ) ) { return $options; }
    $class = '\Delnavazan\Platform\Core\Application\PublicBookingOptionsReadService';
    if ( ! class_exists( $class ) ) { return $options = array(); }
    try { return $options = ( new $class() )->introductoryInstruments(); } catch ( Throwable $e ) { return $options = array(); }
}

/** Keep the public belt and booking select in the same editorial order. */
function dzn_theme_ordered_booking_options(): array {
    $options = dzn_theme_booking_options();
    $order = array( 'تار', 'تمبک', 'سه‌تار', 'پیانو', 'سنتور', 'کمانچه', 'دف', 'آواز', 'تنبور', 'نی', 'ویولن', 'گیتار' );
    $rank = array();
    foreach ( $order as $index => $name ) { $rank[ dzn_theme_booking_normalize_instrument_name( $name ) ] = $index; }
    usort( $options, static function ( $a, $b ) use ( $rank ) {
        $a_name = dzn_theme_booking_normalize_instrument_name( (string) ( $a['name_fa'] ?? '' ) );
        $b_name = dzn_theme_booking_normalize_instrument_name( (string) ( $b['name_fa'] ?? '' ) );
        return ( $rank[ $a_name ] ?? PHP_INT_MAX ) <=> ( $rank[ $b_name ] ?? PHP_INT_MAX ) ?: strcmp( $a_name, $b_name );
    } );
    return $options;
}

/** Normalise Persian instrument labels for matching across the static belt and the canonical catalogue. */
function dzn_theme_booking_normalize_instrument_name( string $name ): string {
    $name = str_replace( array( "\xE2\x80\x8C", 'ي', 'ك' ), array( ' ', 'ی', 'ک' ), $name );
    $normalised = preg_replace( '/\s+/u', ' ', trim( $name ) );
    $normalised = is_string( $normalised ) ? $normalised : '';
    // «آواز سنتی» is the renamed public label of آواز; keep its original
    // static belt/booking position while preserving the legacy alias.
    $aliases = array( 'تنبک' => 'تمبک', 'آواز سنتی' => 'آواز' );
    return $aliases[ $normalised ] ?? $normalised;
}

/**
 * Build the canonical enrolment URL for one homepage instrument tile.
 *
 * The Platform catalogue slug is authoritative; the static tile label is only a
 * lookup key. Returning the catalogue slug here means the enrolment page selects
 * the same instrument even when the Persian display labels differ (for example
 * «سه‌تار» vs «سه تار» or «تنبک» vs «تمبک»).
 */
function dzn_theme_booking_enrol_url( string $name, string $fallback_slug = '' ): string {
    $url = home_url( '/enrol/' );
    $target = dzn_theme_booking_normalize_instrument_name( $name );
    $aliases = array( 'تنبک' => 'تمبک' );
    if ( isset( $aliases[ $target ] ) ) { $target = $aliases[ $target ]; }
    foreach ( dzn_theme_booking_options() as $option ) {
        if ( ! is_array( $option ) ) { continue; }
        $slug = (string) ( $option['slug'] ?? '' );
        $name_fa = (string) ( $option['name_fa'] ?? '' );
        $name_en = (string) ( $option['name_en'] ?? '' );
        $matches_name = '' !== $target && ( $target === dzn_theme_booking_normalize_instrument_name( $name_fa ) || $target === dzn_theme_booking_normalize_instrument_name( $name_en ) );
        $matches_slug = '' !== $fallback_slug && $fallback_slug === $slug;
        if ( '' !== $slug && ( $matches_name || $matches_slug ) ) {
            // Match by the catalogue's exact Persian name. This avoids
            // double-encoding the URL-encoded Persian slug while still letting
            // the enrolment page select the authoritative instrument option.
            return add_query_arg(
                array( 'instrument_name' => '' !== $name_fa ? $name_fa : $name ),
                $url
            );
        }
    }
    return '' !== $fallback_slug
        ? add_query_arg( array( 'instrument' => $fallback_slug, 'instrument_name' => $name ), $url )
        : $url;
}

function dzn_theme_render_booking_route(): void {
    // This page embeds a per-render request token, so it must never be served
    // from a shared cache. The cookie is HttpOnly; JavaScript receives only the
    // matching signed value injected below.
    nocache_headers();
    $booking_csrf = dzn_theme_booking_csrf_token();
    $options = dzn_theme_ordered_booking_options();
    $default_timezone = wp_timezone_string();
    if ( ! $default_timezone || ! in_array( $default_timezone, timezone_identifiers_list(), true ) ) { $default_timezone = 'UTC'; }
    $requested = isset( $_GET['instrument'] ) && is_string( $_GET['instrument'] ) ? sanitize_text_field( wp_unslash( $_GET['instrument'] ) ) : '';
    $requested_name = isset( $_GET['instrument_name'] ) && is_string( $_GET['instrument_name'] ) ? sanitize_text_field( wp_unslash( $_GET['instrument_name'] ) ) : '';
    $selected = null;
    $booking_user = is_user_logged_in() ? wp_get_current_user() : null;
    $booking_profile = array();
    if ( $booking_user && function_exists( 'dzn_theme_platform_student_read' ) ) {
        $student_read = dzn_theme_platform_student_read();
        if ( 'ok' === ( $student_read['state'] ?? '' ) && is_array( $student_read['data']['profile'] ?? null ) ) { $booking_profile = $student_read['data']['profile']; }
    }
    $booking_name = trim( (string) ( $booking_profile['full_name'] ?? ( $booking_user ? $booking_user->display_name : '' ) ) );
    $booking_email = trim( (string) ( $booking_profile['email'] ?? ( $booking_user ? $booking_user->user_email : '' ) ) );
    $booking_country = strtoupper( (string) ( $booking_profile['country_code'] ?? '' ) );
    $booking_city = (string) ( $booking_profile['city'] ?? '' );
    $booking_mobile = (string) ( $booking_profile['mobile'] ?? '' );
    $booking_timezone = (string) ( $booking_profile['timezone'] ?? '' );
    if ( ! in_array( $booking_timezone, timezone_identifiers_list(), true ) ) { $booking_timezone = ''; }
    $booking_locale = (string) ( $booking_profile['locale'] ?? get_locale() );
    $booking_calendar = function_exists( 'dzn_theme_platform_calendar_preference' )
        ? dzn_theme_platform_calendar_preference( (string) ( $booking_profile['calendar_preference'] ?? '' ), $booking_locale )
        : 'gregorian';
    if ( ! in_array( $booking_calendar, array( 'persian', 'gregorian' ), true ) ) { $booking_calendar = 'gregorian'; }
    $iran_brand = dzn_theme_brand_identity();
    $iran_contact_label = (string) ( $iran_brand['teacher_contact_label'] ?? 'مدیر هنری دلنوازان (ایران)' );
    $iran_contact_display = (string) ( $iran_brand['teacher_contact_display'] ?? '09101401910' );
    $iran_contact_href = (string) ( $iran_brand['teacher_contact_href'] ?? 'tel:+989101401910' );
    $support_email = (string) ( $iran_brand['support_email'] ?? 'admin@delnavazan.com' );
    $support_phone_display = (string) ( $iran_brand['phone_display'] ?? '+61 413 413 004' );
    $support_phone_href = (string) ( $iran_brand['phone_href'] ?? 'tel:+61413413004' );
    $booking_intake_suspended = dzn_theme_booking_intake_suspended();
    $render_iran_warning = static function () use ( $booking_country, $iran_contact_label, $iran_contact_display, $iran_contact_href ): void {
        ?>
        <aside class="dzn-booking__notice dzn-booking__iran-warning" data-iran-warning role="note"<?php echo 'IR' === $booking_country ? '' : ' hidden'; ?>>
            <h3>پیش از ادامه بخوانید</h3>
            <p>دلنوازان امکان پذیرش هنرجوی ساکن داخل ایران را ندارد. توصیه می‌کنیم با مؤسسه یا مدرس موسیقی محلی خود در ارتباط باشید؛ در صورت امکان، آموزش حضوری همیشه بر آموزش آنلاین ترجیح داده می‌شود.</p>
            <p>اگر با این حال مایل به ادامه هستید، لطفاً با <strong><?php echo esc_html( $iran_contact_label ); ?></strong> به شمارهٔ <a href="<?php echo esc_url( $iran_contact_href ); ?>" dir="ltr"><?php echo esc_html( $iran_contact_display ); ?></a> تماس بگیرید.</p>
            <p class="dzn-booking__field-help">اگر خارج از ایران زندگی می‌کنید، کشور محل زندگی خود را تغییر دهید تا این هشدار نمایش داده نشود.</p>
        </aside>
        <?php
    };
    foreach ( $options as $option ) {
        if ( ( $requested !== '' && $requested === (string) $option['slug'] ) || ( $requested_name !== '' && ( $requested_name === (string) $option['name_fa'] || $requested_name === (string) $option['name_en'] ) ) ) { $selected = $option; break; }
    }
    ?>
    <main id="main-content" class="site-main dzn-booking" tabindex="-1">
        <div class="dzn-container dzn-booking__container">
            <header class="dzn-booking__heading">
                <p class="dzn-eyebrow">شروع مسیر موسیقی شما</p>
                <h1>درخواست کلاس آشنایی</h1>
                <p class="dzn-booking__heading-note"><strong>رایگان</strong></p>
            </header>
            <?php if ( $booking_intake_suspended ) : ?>
                <section class="dzn-booking__notice" role="status" data-intake-suspended="1">
                    <h2>ثبت درخواست کلاس آشنایی موقتاً متوقف شده است</h2>
                    <p>به‌دلیل اختلال گستردهٔ اینترنت در ایران، ثبت درخواست جدید کلاس آشنایی تا اطلاع بعدی موقتاً متوقف شده است. درخواست‌های ثبت‌شده و فهرست انتظار شما محفوظ می‌ماند و حساب کاربری و پرتال هنرجو در دسترس است.</p>
                    <p>برای هماهنگی یا پیگیری با پشتیبانی تماس بگیرید: <a href="<?php echo esc_url( 'mailto:' . $support_email ); ?>" dir="ltr"><?php echo esc_html( $support_email ); ?></a> · <a href="<?php echo esc_url( $support_phone_href ); ?>" dir="ltr"><?php echo esc_html( $support_phone_display ); ?></a></p>
                    <a href="<?php echo esc_url( home_url( '/' ) ); ?>">بازگشت به صفحهٔ اصلی</a>
                </section>
            <?php elseif ( ! $options ) : ?>
                <section class="dzn-booking__notice" role="status">
                    <h2>ثبت درخواست موقتاً در دسترس نیست</h2>
                    <p>گزینه‌های فعال کلاس آشنایی از سامانهٔ آموزشی دریافت نشد. لطفاً کمی بعد دوباره تلاش کنید یا با دلنوازان تماس بگیرید.</p>
                    <a href="<?php echo esc_url( home_url( '/' ) ); ?>">بازگشت به صفحهٔ اصلی</a>
                </section>
            <?php else : ?>
                <section class="dzn-booking__card" data-dzn-booking data-calendar="<?php echo esc_attr( $booking_calendar ); ?>">
                    <nav class="dzn-booking__progress" aria-label="مراحل درخواست">
                        <ol>
                            <li class="is-current" data-progress="instrument"><button type="button" data-progress-target="instrument"><span>۱</span>انتخاب دوره</button></li>
                            <li data-progress="availability"><button type="button" data-progress-target="availability"><span>۲</span>انتخاب زمان</button></li>
                            <li data-progress="contact"><button type="button" data-progress-target="contact"><span>۳</span>اطلاعات کاربری</button></li>
                        </ol>
                    </nav>
                    <div class="dzn-booking__error" data-error role="alert" hidden></div>
                    <section class="dzn-booking__step is-active" data-step="instrument" aria-labelledby="dzn-booking-instrument-title">
                        <div class="dzn-booking__intro-caption">
                            <ul>
                                <li>تمام کلاس‌ها <strong>به‌صورت آنلاین و خصوصی</strong>، از طریق پلتفرم گوگل با اشتراک حرفه‌ای برگزار می‌شوند.</li>
                                <li>دلنوازان مجموعه‌ای مستقر در استرالیا با دفتر فعال در ایران برای هماهنگی استادان و سفارش ساز است.</li>
                                <li><strong>استادان مستقر در ایران هستند</strong> و توسط مدیر هنری دلنوازان انتخاب و تأیید صلاحیت می‌شوند.</li>
                                <li>بعد از جلسه آشنایی و تکمیل ثبت‌نام، پرداخت‌ها از طریق <strong>درگاه مالی کشور شما</strong> با سیستم بین‌المللی استرایپ، مستقل از دلنوازان انجام می‌شود.</li>
                                <li>ما قیمت‌ها و پرسش‌های رایج شما را در <a href="<?php echo esc_url( home_url( '/' ) ); ?>">صفحه اصلی</a> پاسخ داده‌ایم؛ لطفاً مطالعه کنید.</li>
                            </ul>
                        </div>
                        <p class="dzn-booking__kicker">قدم اول</p>
                        <h2 id="dzn-booking-instrument-title" tabindex="-1">دورهٔ آموزشی خود را انتخاب کنید</h2>
                        <div class="dzn-booking__instrument-grid" role="group" aria-label="انتخاب ساز">
                            <?php foreach ( $options as $option ) : ?>
                                <button class="dzn-booking__instrument<?php echo $selected && (int) $selected['id'] === (int) $option['id'] ? ' is-selected' : ''; ?>" type="button" data-instrument-choice="<?php echo esc_attr( (string) $option['id'] ); ?>" aria-pressed="<?php echo $selected && (int) $selected['id'] === (int) $option['id'] ? 'true' : 'false'; ?>">
                                    <?php $instrument_image = dzn_theme_instrument_image( (string) $option['name_fa'] ); if ( '' === $instrument_image ) { $instrument_image = dzn_theme_instrument_image( (string) $option['name_en'] ); } if ( '' === $instrument_image ) { $instrument_image = dzn_theme_instrument_image( (string) $option['slug'] ); } if ( '' !== $instrument_image ) : ?><img class="dzn-booking__instrument-image" src="<?php echo esc_url( get_theme_file_uri( 'assets/images/' . $instrument_image ) ); ?>" alt=""><?php else : ?><span class="dzn-booking__instrument-mark" aria-hidden="true">♫</span><?php endif; ?>
                                    <span class="dzn-booking__instrument-name"><?php echo esc_html( $option['name_fa'] ?: $option['name_en'] ); ?></span>
                                    <span class="dzn-booking__instrument-action">انتخاب دوره</span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <select id="dzn-booking-instrument" data-instrument required aria-label="ساز موردنظر" class="dzn-booking__instrument-source">
                            <option value="">انتخاب ساز</option>
                            <?php foreach ( $options as $option ) : ?>
                                <option value="<?php echo esc_attr( (string) $option['id'] ); ?>" data-course="<?php echo esc_attr( (string) $option['course_id'] ); ?>" data-duration="<?php echo esc_attr( (string) $option['duration_minutes'] ); ?>" data-buffer="<?php echo esc_attr( (string) $option['buffer_minutes'] ); ?>" <?php selected( $selected && (int) $selected['id'] === (int) $option['id'] ); ?>>
                                    <?php echo esc_html( $option['name_fa'] ?: $option['name_en'] ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="dzn-booking__actions">
                            <a class="dzn-booking__back" href="<?php echo esc_url( home_url( '/' ) ); ?>">بازگشت به صفحهٔ اصلی</a>
                            <button class="dzn-booking__button" type="button" data-next="availability">انتخاب زمان</button>
                        </div>
                    </section>
                    <section class="dzn-booking__step" data-step="availability" aria-labelledby="dzn-booking-availability-title" hidden>
                        <p class="dzn-booking__kicker">قدم دوم · زمان جلسه</p>
                        <h2 id="dzn-booking-availability-title" tabindex="-1">روز و ساعت خود را انتخاب کنید</h2>
                        <p class="dzn-booking__step-caption">تاریخ و ساعت بر اساس کشور و منطقهٔ زمانی شما نمایش داده می‌شود.</p>
                        <div class="dzn-booking__intro">
                            <p class="dzn-booking__intro-caption">می‌توانید تا <strong>۳ زمان</strong> دلخواه را به ترتیب اولویت انتخاب کنید.</p>
                            <p class="dzn-booking__intro-key">
                                <span>رنگ هر زمان در فهرست، وضعیت تناسب آن را نشان می‌دهد:</span>
                                <span><i class="is-strong" aria-hidden="true"></i>تناسب زمانی خوب</span>
                                <span><i class="is-possible" aria-hidden="true"></i>امکان محدود</span>
                                <span><i class="is-none" aria-hidden="true"></i>قابل درخواست</span>
                            </p>
                        </div>
                        <div class="dzn-booking__calendar">
                            <div class="dzn-booking__calendar-heading">
                                <button type="button" class="dzn-booking__calendar-nav" data-calendar-prev aria-label="ماه قبل">‹</button>
                                <h3 data-calendar-label aria-live="polite"></h3>
                                <button type="button" class="dzn-booking__calendar-nav" data-calendar-next aria-label="ماه بعد">›</button>
                            </div>
                            <div class="dzn-booking__calendar-grid" data-calendar-weekdays aria-hidden="true"></div>
                            <div class="dzn-booking__calendar-grid" data-calendar role="group" aria-label="انتخاب روز" tabindex="-1"></div>
                        </div>
                        <p class="dzn-booking__time-guidance">اگر زمان مناسب را در فهرست نمی‌بینید، نزدیک‌ترین زمان را انتخاب کنید تا با مدرس هماهنگ شود.</p>
                        <section class="dzn-booking__day-times" data-day-times hidden aria-labelledby="dzn-booking-day-title">
                            <h3 id="dzn-booking-day-title" data-day-title>زمان‌های پیشنهادی</h3>
                            <div class="dzn-booking__availability-key" role="note" aria-labelledby="dzn-booking-availability-key-title">
                                <p class="dzn-booking__availability-key-title" id="dzn-booking-availability-key-title">رنگ هر زمان وضعیت تناسب آن را نشان می‌دهد، نه کل روز؛ زمان بدون رنگ هنوز مدرس منطبق ندارد اما قابل درخواست است.</p>
                                <div class="dzn-booking__availability-key-items">
                                    <span><i class="is-strong" aria-hidden="true"></i>تناسب زمانی خوب</span>
                                    <span><i class="is-possible" aria-hidden="true"></i>امکان محدود</span>
                                    <span title="هنوز استادی منطبق نیست؛ همچنان قابل درخواست است"><i class="is-none" aria-hidden="true"></i>قابل درخواست</span>
                                </div>
                            </div>
                            <div class="dzn-booking__time-options" data-time-options></div>
                        </section>
                        <div class="dzn-booking__preference-heading">
                            <h3>اولویت‌های شما</h3><span data-preference-count>۰ از ۳</span>
                        </div>
                        <ol class="dzn-booking__times" data-times aria-label="زمان‌های انتخابی به ترتیب اولویت" aria-live="polite"></ol>
                        <div class="dzn-booking__actions">
                            <button class="dzn-booking__button dzn-booking__button--secondary" type="button" data-back="instrument">بازگشت به انتخاب ساز</button>
                            <button class="dzn-booking__button" type="button" data-next="contact">ادامه به اطلاعات شما</button>
                        </div>
                    </section>
                    <section class="dzn-booking__step" data-step="contact" aria-labelledby="dzn-booking-contact-title" hidden>
                        <p class="dzn-booking__kicker">قدم سوم</p>
                        <h2 id="dzn-booking-contact-title" tabindex="-1">اطلاعات کاربری خود را وارد کنید</h2>
                        <div class="dzn-booking__fields">
                            <div><label for="dzn-booking-name">نام کامل</label><input id="dzn-booking-name" data-contact="full_name" autocomplete="name" maxlength="191" value="<?php echo esc_attr( $booking_name ); ?>" required></div>
                            <div><label for="dzn-booking-email">ایمیل</label><input id="dzn-booking-email" data-contact="email" type="email" autocomplete="email" maxlength="191" value="<?php echo esc_attr( $booking_email ); ?>" <?php echo $booking_user ? 'readonly' : ''; ?> required><p class="dzn-booking__field-help"><?php echo $booking_user ? 'این درخواست به حساب واردشده و پروندهٔ هنرجویی همان حساب متصل می‌شود.' : 'با این ایمیل یک حساب هنرجویی ساخته می‌شود؛ اگر از قبل حساب دارید، رمز همان حساب ورود شما را تأیید می‌کند.'; ?></p></div>
                            <?php if ( ! $booking_user ) : ?>
                            <div><label for="dzn-booking-password">رمز حساب</label><input id="dzn-booking-password" data-account-password type="password" autocomplete="new-password" minlength="8" maxlength="4096" aria-describedby="dzn-booking-password-help" required><p class="dzn-booking__field-help" id="dzn-booking-password-help">دست‌کم ۸ نویسه. اگر از قبل حساب دارید، رمز همان حساب را وارد کنید.</p></div>
                            <div><label for="dzn-booking-password-confirmation">تکرار رمز حساب</label><input id="dzn-booking-password-confirmation" data-account-password-confirmation type="password" autocomplete="new-password" minlength="8" maxlength="4096" aria-describedby="dzn-booking-password-confirmation-help" required><p class="dzn-booking__field-help" id="dzn-booking-password-confirmation-help">همان رمزی که در بخش بالا وارد کردید.</p></div>
                            <?php endif; ?>
                            <div><label for="dzn-booking-country">کشور محل زندگی</label><select id="dzn-booking-country" data-contact="country" autocomplete="country" required>
                                <option value="">انتخاب کشور</option>
                                <?php foreach ( dzn_theme_platform_country_options() as $dzn_country_code => $dzn_country_name ) : ?><option value="<?php echo esc_attr( $dzn_country_code ); ?>" <?php selected( $booking_country, $dzn_country_code ); ?>><?php echo esc_html( $dzn_country_name ); ?></option><?php endforeach; ?>
                            </select></div>
                            <div><label for="dzn-booking-city">شهر محل زندگی</label><input id="dzn-booking-city" data-contact="city" autocomplete="address-level2" list="dzn-booking-city-list" maxlength="191" value="<?php echo esc_attr( $booking_city ); ?>" required><datalist id="dzn-booking-city-list" data-city-list></datalist></div>
                            <div class="dzn-booking__field--wide"><label for="dzn-booking-mobile">شمارهٔ موبایل</label><input id="dzn-booking-mobile" data-contact="mobile" type="tel" dir="ltr" autocomplete="tel" placeholder="+61 ..." maxlength="32" value="<?php echo esc_attr( $booking_mobile ); ?>" required><p class="dzn-booking__field-help" data-phone-hint>پیش‌شمارهٔ بین‌المللی از کشور شما پیشنهاد می‌شود و قابل ویرایش است.</p></div>
                        <div class="dzn-booking__timezone dzn-booking__field--wide" data-timezone-note>
                            <strong>منطقهٔ زمانی انتخاب‌شده</strong><span class="dzn-booking__timezone-copy">همهٔ تاریخ‌ها و ساعت‌های درخواست بر اساس این منطقهٔ زمانی نمایش داده می‌شوند.</span>
                            <label for="dzn-booking-timezone">منطقهٔ زمانی</label>
                            <select id="dzn-booking-timezone" data-timezone<?php echo $booking_timezone ? ' data-prefilled="1"' : ''; ?> required>
                                <optgroup label="مناطق پرکاربرد دلنوازان">
                                    <option value="Australia/Brisbane" <?php selected( $booking_timezone, 'Australia/Brisbane' ); ?>>استرالیا — بریزبن</option>
                                    <option value="Australia/Sydney">استرالیا — سیدنی / ملبورن</option>
                                    <option value="Pacific/Auckland">نیوزیلند — اوکلند</option>
                                    <option value="America/Los_Angeles">آمریکا / کانادا — غرب</option>
                                    <option value="America/New_York">آمریکا / کانادا — شرق</option>
                                    <option value="Europe/London">بریتانیا — لندن</option>
                                    <option value="Europe/Berlin">اروپای مرکزی</option>
                                    <option value="Asia/Dubai">امارات — دبی</option>
                                    <option value="Asia/Tehran">ایران — تهران</option>
                                </optgroup>
                                <optgroup label="همهٔ مناطق زمانی">
                                <?php echo wp_timezone_choice( $booking_timezone ?: $default_timezone, get_user_locale() ); ?>
                                </optgroup>
                            </select>
                            <p>منطقهٔ زمانی دستگاه شما در صورت شناسایی به‌طور خودکار انتخاب می‌شود؛ در صورت نیاز می‌توانید آن را تغییر دهید.</p>
                        </div>
                        </div>
                        <?php $render_iran_warning(); ?>
                        <p class="dzn-booking__whatsapp-note">شمارهٔ موبایل شما برای تماس و هماهنگی این درخواست استفاده می‌شود. اعلان‌های واتساپ یا پیامک فقط در صورت فعال بودن آن کانال ارسال می‌شوند.</p>
                        <div class="dzn-booking__consents">
                            <label class="dzn-booking__privacy dzn-booking__consent"><input type="checkbox" data-privacy data-adult-attested required> <span><strong>۱۸ سال یا بیشتر دارم</strong> و می‌پذیرم اطلاعات تماس و زمان‌های پیشنهادی من برای بررسی این درخواست در دلنوازان ثبت شود. این اطلاعات تا زمانی که برای ارائهٔ خدمت، حل اختلاف یا الزام قانونی لازم باشد نگهداری می‌شود.<span class="dzn-booking__consent-note">برای هنرجوی زیر ۱۸ سال، پیش از ثبت با پشتیبانی تماس بگیرید.</span></span></label>
                            <label class="dzn-booking__privacy dzn-booking__consent"><input type="checkbox" data-booking-consent> <span>رضایت <strong>اختیاری و جداگانه</strong> برای استفادهٔ پژوهشی و آموزش مدل از ضبط‌های کلاس: ضبط‌های کلاس شما هرگز منتشر نمی‌شوند و داده‌ها فقط برای پژوهش، آموزش مدل و کنترل کیفیت استفاده می‌شوند. این رضایت پژوهشی اختیاری است و هر زمان می‌توانید آن را پس بگیرید؛ ضبط کلاس فقط با رضایت جداگانهٔ خودتان در پرتال انجام می‌شود. <a href="<?php echo esc_url( home_url( '/privacy-policy/' ) ); ?>" target="_blank" rel="noopener">سیاست حریم خصوصی</a>، <a href="<?php echo esc_url( home_url( '/terms-and-conditions/' ) ); ?>" target="_blank" rel="noopener">شرایط و ضوابط</a> و <a href="<?php echo esc_url( home_url( '/recording-and-ai-policy/' ) ); ?>" target="_blank" rel="noopener">سیاست ضبط</a> را خوانده‌ام.<span class="dzn-booking__consent-note">اختیاری؛ بدون آن هم درخواست ثبت می‌شود. رضایت ضبط کلاس جداگانه و در پرتال هنرجو ثبت می‌شود.</span></span></label>
                            <p class="dzn-booking__help dzn-booking__policy-links">این درخواست رایگان است و در این مرحله پرداختی انجام نمی‌شود. <a href="<?php echo esc_url( home_url( '/cancellation-and-refunds/' ) ); ?>" target="_blank" rel="noopener noreferrer">سیاست لغو و بازپرداخت</a> را بخوانید.</p>
                        </div>
                        <div class="dzn-booking__actions">
                            <button class="dzn-booking__button dzn-booking__button--secondary" type="button" data-back="availability">بازگشت به انتخاب زمان</button>
                            <button class="dzn-booking__button" type="button" data-next="review">مرور و تأیید درخواست</button>
                        </div>
                    </section>

                    <section class="dzn-booking__step" data-step="review" aria-labelledby="dzn-booking-review-title" hidden>
                        <p class="dzn-booking__kicker">بازبینی نهایی</p>
                        <h2 id="dzn-booking-review-title" tabindex="-1">خلاصهٔ درخواست شما</h2>
                        <?php $render_iran_warning(); ?>
                        <div class="dzn-booking__inline-review">
                            <h3>خلاصهٔ درخواست</h3><div data-review class="dzn-booking__review"></div>
                            <aside class="dzn-booking__notice dzn-booking__summary-note">
                                <h4><?php echo esc_html( function_exists( 'dzn_theme_introductory_pricing_note' ) ? dzn_theme_introductory_pricing_note() : 'کلاس آشنایی' ); ?></h4>
                                <ul>
                                    <li>زمان‌های پیشنهادی شما برای بررسی و تأیید به استاد ارسال می‌شود؛ پس از تأیید، اعلان دریافت می‌کنید.</li>
                                    <li>ممکن است استاد برای هماهنگی زمان مناسب‌تر مستقیماً از طریق واتساپ با شما تماس بگیرد.</li>
                                    <li>در روز و ساعت تأییدشده، دکمهٔ ورود به کلاس ۳۰ دقیقه پیش از شروع در حساب کاربری شما فعال می‌شود.</li>
                                    <li>پس از کلاس آشنایی، درخواست تکمیل ثبت‌نام در بخش مالی حساب کاربری شما نمایش داده می‌شود.</li>
                                    <li>با پرداخت شهریه، ۱۲ جلسه به‌صورت خودکار ایجاد می‌شود، زمان شما رزرو می‌ماند و کلاس‌ها در همان روز و ساعت ادامه پیدا می‌کنند.</li>
                                    <li>تیم دلنوازان همیشه مشتاق شنیدن صدای گرم شماست؛ در صورت نیاز می‌توانید از طریق واتساپ، ایمیل یا اینستاگرام با ما تماس بگیرید.</li>
                                </ul>
                                <p class="dzn-booking__summary-note-copy">شهریهٔ ترم پیش از آغاز کلاس‌های منظم پرداخت می‌شود؛ روز و ساعتی که برای کلاس آشنایی هماهنگ می‌شود، همان روز و ساعت کلاس شما در سراسر ترم خواهد بود، مگر اینکه با استاد خود توافق دیگری داشته باشید.</p>
                            </aside>
                        </div>
                        <div class="dzn-booking__actions">
                            <button class="dzn-booking__button dzn-booking__button--secondary" type="button" data-edit-details>ویرایش اطلاعات</button>
                            <button class="dzn-booking__button" type="button" data-submit>ثبت درخواست کلاس آشنایی</button>
                        </div>
                    </section>
                    <section class="dzn-booking__step dzn-booking__success" data-step="success" aria-labelledby="dzn-booking-success-title" hidden>
                        <p class="dzn-booking__kicker">درخواست ثبت شد</p>
                        <h2 id="dzn-booking-success-title" tabindex="-1">درخواست شما برای بررسی ارسال شد</h2>
                        <p>این شماره را برای پیگیری نگه دارید:</p>
                        <p class="dzn-booking__reference" data-reference dir="ltr"></p>
                        <p>زمان‌های پیشنهادی شما:</p>
                        <ul class="dzn-booking__success-times" data-success-times></ul>
                        <p data-consent-result role="status" hidden></p>
                        <p>هنوز زمان جلسه تأیید یا رزرو نشده است. درخواست در حساب هنرجویی شما با وضعیت در انتظار بررسی نمایش داده می‌شود.</p>
                        <a class="dzn-booking__button" data-dashboard-link href="<?php echo esc_url( home_url( '/student-portal/' ) ); ?>">رفتن به داشبورد هنرجو</a>
                    </section>
                    <dialog class="dzn-booking__dialog" data-iran-dialog aria-labelledby="dzn-booking-iran-dialog-title">
                        <div class="dzn-booking__dialog-body">
                            <p class="dzn-booking__kicker">توجه</p>
                            <h2 id="dzn-booking-iran-dialog-title">دلنوازان در ایران هنرجو نمی‌پذیرد</h2>
                            <p>دلنوازان امکان پذیرش هنرجوی ساکن داخل ایران را ندارد. توصیه می‌کنیم با مؤسسه یا مدرس موسیقی محلی خود در ارتباط باشید؛ در صورت امکان، آموزش حضوری همیشه بر آموزش آنلاین ترجیح داده می‌شود.</p>
                            <p>اگر با این حال مایل به ادامه هستید، لطفاً با <strong><?php echo esc_html( $iran_contact_label ); ?></strong> به شمارهٔ <a href="<?php echo esc_url( $iran_contact_href ); ?>" dir="ltr"><?php echo esc_html( $iran_contact_display ); ?></a> تماس بگیرید.</p>
                            <p class="dzn-booking__field-help">اگر خارج از ایران زندگی می‌کنید، بازگردید و کشور محل زندگی خود را تغییر دهید.</p>
                            <div class="dzn-booking__dialog-actions">
                                <button type="button" class="dzn-booking__button" data-iran-continue>متوجه شدم، ادامه می‌دهم</button>
                                <button type="button" class="dzn-booking__button dzn-booking__button--secondary" data-iran-cancel>بازگشت و تغییر کشور</button>
                            </div>
                        </div>
                    </dialog>
                </section>
            <?php endif; ?>
        </div>
    </main>
    <?php
}

function dzn_theme_enqueue_booking_assets(): void {
    $script_path = get_theme_file_path( 'assets/js/booking.js' );
    $style_path = get_theme_file_path( 'assets/css/booking.css' );
    wp_enqueue_style( 'delnavazan-booking', get_theme_file_uri( 'assets/css/booking.css' ), array( 'delnavazan-theme' ), file_exists( $style_path ) ? (string) filemtime( $style_path ) : wp_get_theme()->get( 'Version' ) );
    wp_enqueue_script( 'delnavazan-booking', get_theme_file_uri( 'assets/js/booking.js' ), array(), file_exists( $script_path ) ? (string) filemtime( $script_path ) : wp_get_theme()->get( 'Version' ), array( 'strategy' => 'defer', 'in_footer' => true ) );
    wp_localize_script( 'delnavazan-booking', 'dznBooking', array( 'apiRoot' => esc_url_raw( rest_url() ), 'privacyVersion' => class_exists( '\\Delnavazan\\Platform\\Core\\Application\\BookingRequestValidationService' ) ? \Delnavazan\Platform\Core\Application\BookingRequestValidationService::PRIVACY_NOTICE_VERSION : '2026-09-05', 'restNonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '', 'csrfToken' => dzn_theme_booking_csrf_token(), 'horizonDays' => dzn_theme_booking_horizon_days() ) );
}

function dzn_theme_booking_csrf_token(): string {
    static $token = null;
    if ( is_string( $token ) ) { return $token; }
    $controller = '\\Delnavazan\\Platform\\Public\\BookingRequestRestController';
    if ( ! class_exists( $controller ) || headers_sent() ) { return $token = ''; }
    $token = $controller::issueCsrfToken();
    setcookie( 'dzn_booking_csrf', $token, array(
        'expires' => 0,
        'path' => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
        'domain' => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
        'secure' => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ) );
    $_COOKIE['dzn_booking_csrf'] = $token;
    return $token;
}

/** Effective public booking window, shared with the server-side intake guard. */
function dzn_theme_booking_horizon_days(): int {
    $class = '\\Delnavazan\\Platform\\Core\\Application\\BookingRequestValidationService';
    if ( class_exists( $class ) ) {
        try {
            $days = (int) ( $class::horizonConfiguration()['days'] ?? 90 );
            if ( $days >= 1 && $days <= 728 ) { return $days; }
        } catch ( Throwable ) {
            // Fall through to the built-in default.
        }
    }
    return 90;
}
