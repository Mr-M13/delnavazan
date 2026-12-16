<?php
namespace Delnavazan\Platform\Core\Configuration;

/**
 * One searchable catalogue for every value the Academy Configuration Centre can manage.
 *
 * The catalogue is deliberately data-only and WordPress-free. It describes what a value means,
 * how it is validated, its safe default, which surface it affects, and whether a change is
 * wording only or delegates to an existing canonical authority. Runtime storage lives in the
 * versioned configuration tables (unified values) or in the owning canonical service (regional
 * pricing and notification templates), never in a second competing store.
 */
final class ConfigurationCatalogue {
    public const VERSION = '2026-12-16-v1';

    /** @return array<string,array{label_en:string,label_fa:string,description_en:string,description_fa:string,order:int,managed_by?:string}> */
    public static function sections(): array {
        return array(
            'content' => array(
                'label_en' => 'Content',
                'label_fa' => 'محتوا و متن‌ها',
                'description_en' => 'Public homepage wording, academy information, help text, dashboard notices, footer and SEO metadata.',
                'description_fa' => 'متن صفحهٔ اصلی، اطلاعات آموزشگاه، راهنما، پیام‌های داشبورد، پابرگ و اطلاعات سئو.',
                'order' => 10,
            ),
            'notifications' => array(
                'label_en' => 'Notifications',
                'label_fa' => 'مرکز اطلاع‌رسانی',
                'description_en' => 'Email, portal, SMS and WhatsApp template copy, provider mappings, previews, version history and reminder timing. Templates stay with the canonical notification authority and Meta approval is tracked separately.',
                'description_fa' => 'متن ایمیل، پرتال، پیامک و واتس‌اپ، نگاشت ارائه‌دهنده، پیش‌نمایش، تاریخچه و زمان یادآوری‌ها. قالب‌ها در مرجع اصلی اطلاع‌رسانی می‌مانند و تأیید متا جداگانه ثبت می‌شود.',
                'order' => 20,
                'managed_by' => 'NotificationTemplateLibrary',
            ),
            'appearance' => array(
                'label_en' => 'Appearance',
                'label_fa' => 'ظاهر و طراحی',
                'description_en' => 'Structured brand colour, typography, button, radius, spacing, layout and dashboard tokens. Brand colours and structured tokens are managed here; the canonical App settings own the PWA manifest identity/icon and validated logo attachment.',
                'description_fa' => 'توکن‌های ساخت‌یافتهٔ رنگ، قلم، دکمه، گردی گوشه، فاصله، چیدمان و داشبورد. رنگ‌ها و توکن‌های ساخت‌یافته اینجا مدیریت می‌شوند؛ هویت و آیکون مانیفست برنامه و پیوست لوگوی معتبر در تنظیمات برنامه می‌مانند.',
                'order' => 30,
            ),
            'policies' => array(
                'label_en' => 'Policies',
                'label_fa' => 'سیاست‌ها',
                'description_en' => 'Customer-facing policy wording is separate from executable rules. Executable cancellation, renewal, payment and booking rules stay in their canonical policy authorities.',
                'description_fa' => 'متن سیاست‌ها از قواعد اجرایی جداست. قواعد اجرایی لغو، تمدید، پرداخت و رزرو در مراجع اصلی خود باقی می‌مانند.',
                'order' => 40,
            ),
            'pricing' => array(
                'label_en' => 'Pricing and commercial',
                'label_fa' => 'قیمت‌گذاری و تجاری',
                'description_en' => 'Regional prices are versioned by the canonical regional pricing authority with effective dates. Accepted arrangements, invoices, payment plans and enrolments keep their frozen price snapshots.',
                'description_fa' => 'قیمت‌های منطقه‌ای با تاریخ اعتبار در مرجع اصلی قیمت‌گذاری نسخه‌بندی می‌شوند. توافق‌ها، صورت‌حساب‌ها، برنامه‌های پرداخت و ثبت‌نام‌های پذیرفته‌شده قیمت قطعی خود را حفظ می‌کنند.',
                'order' => 50,
                'managed_by' => 'RegionalPricingService',
            ),
            'business_parameters' => array(
                'label_en' => 'Business parameters',
                'label_fa' => 'پارامترهای کسب‌وکار',
                'description_en' => 'Validated operational timing and thresholds. Each parameter shows its type, range, unit, default, scope, effective behaviour and dependencies; unsupported constants are not exposed for editing.',
                'description_fa' => 'زمان‌بندی‌ها و آستانه‌های عملیاتی معتبر. هر پارامتر نوع، بازه، واحد، پیش‌فرض، دامنه، رفتار اعتبار و وابستگی‌ها را نشان می‌دهد؛ ثابت‌های پشتیبانی‌نشده برای ویرایش نمایش داده نمی‌شوند.',
                'order' => 60,
            ),
            'features' => array(
                'label_en' => 'Features',
                'label_fa' => 'قابلیت‌ها',
                'description_en' => 'Controlled switches for eligible non-essential presentation features. These switches never bypass permissions, payments, security, booking or enrolment rules.',
                'description_fa' => 'کلیدهای کنترل‌شده برای قابلیت‌های غیرضروری ظاهری. این کلیدها هرگز مجوزها، پرداخت، امنیت، رزرو یا قواعد ثبت‌نام را دور نمی‌زنند.',
                'order' => 70,
            ),
            'navigation' => array(
                'label_en' => 'Navigation',
                'label_fa' => 'ناوبری',
                'description_en' => 'Labels, ordering, visibility and role presentation for supported navigation destinations. Hiding an item is presentation only and never changes authorisation.',
                'description_fa' => 'برچسب، ترتیب، نمایش و نقش برای مقصدهای پشتیبانی‌شدهٔ ناوبری. پنهان‌کردن یک مورد فقط ظاهری است و هرگز دسترسی را تغییر نمی‌دهد.',
                'order' => 80,
            ),
            'translations' => array(
                'label_en' => 'Translations',
                'label_fa' => 'ترجمه‌ها',
                'description_en' => 'Central editable Persian and English terminology with search, fallback and placeholder validation while preserving RTL presentation.',
                'description_fa' => 'واژگان مرکزی قابل ویرایش فارسی و انگلیسی همراه با جست‌وجو، جایگزین و اعتبارسنجی متغیرها با حفظ نمایش راست‌به‌چپ.',
                'order' => 90,
            ),
            'announcements' => array(
                'label_en' => 'Announcements',
                'label_fa' => 'اطلاعیه‌ها',
                'description_en' => 'Scheduled public, student, teacher and maintenance banners with audience, start and expiry control.',
                'description_fa' => 'بنرهای زمان‌بندی‌شدهٔ عمومی، هنرجو، مدرس و نگهداری با کنترل مخاطب، شروع و پایان.',
                'order' => 100,
            ),
        );
    }

    /** @return array<string,array> key => definition */
    public static function all(): array {
        static $all = null;
        if ($all !== null) return $all;
        $all = array_merge(
            self::contentDefinitions(),
            self::appearanceDefinitions(),
            self::policyDefinitions(),
            self::businessDefinitions(),
            self::featureDefinitions(),
            self::navigationDefinitions(),
            self::translationDefinitions(),
            self::announcementDefinitions()
        );
        ksort($all, SORT_STRING);
        return $all;
    }

    public static function get(string $key): ?array { return self::all()[$key] ?? null; }

    public static function has(string $key): bool { return isset(self::all()[$key]); }

    /** @return array<string,array> */
    public static function keysForSection(string $section): array {
        $out = array();
        foreach (self::all() as $key => $def) {
            if (($def['section'] ?? '') === $section) $out[$key] = $def;
        }
        return $out;
    }

    /** @return array<int,array> */
    public static function search(string $query = '', string $section = ''): array {
        $query = trim(mb_strtolower($query));
        $out = array();
        foreach (self::all() as $key => $def) {
            if ($section !== '' && ($def['section'] ?? '') !== $section) continue;
            if ($query !== '') {
                $haystack = mb_strtolower(implode(' ', array(
                    $key,
                    (string)($def['label_en'] ?? ''),
                    (string)($def['label_fa'] ?? ''),
                    (string)($def['description_en'] ?? ''),
                    (string)($def['description_fa'] ?? ''),
                    (string)($def['section'] ?? ''),
                )));
                if (strpos($haystack, $query) === false) continue;
            }
            $out[$key] = $def;
        }
        return $out;
    }

    private static function base(string $key, string $section, string $labelEn, string $labelFa, string $descriptionEn, string $descriptionFa, string $type, $default, array $extra = array()): array {
        return array_merge(array(
            'key' => $key,
            'section' => $section,
            'label_en' => $labelEn,
            'label_fa' => $labelFa,
            'description_en' => $descriptionEn,
            'description_fa' => $descriptionFa,
            'type' => $type,
            'default' => $default,
            'scope' => 'public',
            'effective_behavior' => 'immediate',
            'dependencies' => array(),
            'sensitive' => false,
            'requires_confirmation' => false,
            'editable' => true,
            'wording_only' => false,
            'max_length' => 500,
            'search_terms' => '',
        ), $extra);
    }

    private static function contentDefinitions(): array {
        $s = 'content';
        return array(
            'content.home.hero_eyebrow' => self::base('content.home.hero_eyebrow', $s, 'Homepage eyebrow', 'پیش‌عنوان صفحهٔ اصلی', 'Small label above the main homepage title.', 'برچسب کوچک بالای عنوان اصلی صفحهٔ اصلی.', 'text', 'دلنوازان', array('max_length' => 80, 'search_terms' => 'homepage hero eyebrow')),
            'content.home.hero_title' => self::base('content.home.hero_title', $s, 'Homepage title', 'عنوان صفحهٔ اصلی', 'Main homepage heading. Use Enter for a line break.', 'عنوان اصلی صفحهٔ اصلی. برای خط جدید Enter بزنید.', 'textarea', "موسیقی ایرانی؛\nبرای ایرانیان دور از وطن", array('max_length' => 180, 'search_terms' => 'homepage heading title hero')),
            'content.home.hero_lead' => self::base('content.home.hero_lead', $s, 'Homepage introduction', 'متن معرفی صفحهٔ اصلی', 'Short introduction below the homepage title.', 'معرفی کوتاه زیر عنوان صفحهٔ اصلی.', 'textarea', 'یادگیری آنلاین موسیقی ایرانی و کلاسیک برای فارسی‌زبانانِ خارج از ایران', array('max_length' => 400)),
            'content.home.cta_label' => self::base('content.home.cta_label', $s, 'Homepage button label', 'برچسب دکمهٔ صفحهٔ اصلی', 'Label of the main enrolment button on the homepage.', 'برچسب دکمهٔ اصلی ثبت‌نام در صفحهٔ اصلی.', 'text', 'ثبت‌نام', array('max_length' => 40, 'scope' => 'public')),
            'content.home.story_heading' => self::base('content.home.story_heading', $s, 'Story section heading', 'عنوان بخش روایت', 'Heading for the “why Delnavazan” story section.', 'عنوان بخش «چرا دلنوازان؟».', 'text', 'چرا دلنوازان؟', array('max_length' => 120)),
            'content.home.enrol_heading' => self::base('content.home.enrol_heading', $s, 'Enrolment steps heading', 'عنوان مراحل ثبت‌نام', 'Heading for the enrolment process section.', 'عنوان بخش مراحل ثبت‌نام.', 'text', 'چطور ثبت‌نام کنم؟', array('max_length' => 120)),
            'content.home.pricing_heading' => self::base('content.home.pricing_heading', $s, 'Pricing heading', 'عنوان شهریه', 'Heading above the regional term price section.', 'عنوان بالای بخش شهریهٔ منطقه‌ای ترم.', 'text', 'شهریهٔ یک ترم', array('max_length' => 120)),
            'content.home.faq_heading' => self::base('content.home.faq_heading', $s, 'FAQ heading', 'عنوان پرسش‌های متداول', 'Heading for the public FAQ section.', 'عنوان بخش پرسش‌های متداول عمومی.', 'text', 'پرسش‌های متداول', array('max_length' => 120)),
            'content.home.faq_intro' => self::base('content.home.faq_intro', $s, 'FAQ introduction', 'معرفی پرسش‌های متداول', 'Short sentence beside the FAQ heading.', 'جملهٔ کوتاه کنار عنوان پرسش‌های متداول.', 'textarea', 'پاسخ کوتاه به سؤال‌هایی که بیشتر هنرجویان پیش از ثبت‌نام دارند.', array('max_length' => 300)),
            'content.home.journal_heading' => self::base('content.home.journal_heading', $s, 'Journal heading', 'عنوان مجله', 'Heading for the homepage journal section.', 'عنوان بخش مجلهٔ صفحهٔ اصلی.', 'text', 'مجلهٔ دلنوازان', array('max_length' => 120)),
            'content.home.notice_html' => self::base('content.home.notice_html', $s, 'Homepage notice', 'اطلاعیهٔ صفحهٔ اصلی', 'Optional safe notice shown below the homepage hero. Executable HTML, scripts and unsafe links are rejected.', 'اطلاعیهٔ ایمن اختیاری زیر بخش نخست صفحهٔ اصلی. کد اجرایی، اسکریپت و پیوند ناایمن رد می‌شود.', 'html', '', array('max_length' => 2000, 'search_terms' => 'notice html html safe')),
            'content.about.academy_description' => self::base('content.about.academy_description', $s, 'Academy public description', 'معرفی عمومی آموزشگاه', 'Public academy information reused by content surfaces.', 'اطلاعات عمومی آموزشگاه برای استفاده در بخش‌های محتوایی.', 'textarea', 'دلنوازان، آموزشگاه آنلاین موسیقی ایرانی و کلاسیک برای فارسی‌زبانان خارج از ایران است.', array('max_length' => 600)),
            'content.faq.help_text' => self::base('content.faq.help_text', $s, 'FAQ help text', 'متن راهنمای پرسش‌ها', 'Helper text shown with public FAQs.', 'متن راهنما کنار پرسش‌های متداول عمومی.', 'textarea', '', array('max_length' => 600)),
            'content.admin.dashboard_instructions' => self::base('content.admin.dashboard_instructions', $s, 'Dashboard instructions', 'راهنمای داشبورد', 'Plain guidance shown at the top of Academy Dashboard pages when non-empty.', 'راهنمای متنی بالای صفحه‌های داشبورد آکادمی در صورت پر بودن.', 'textarea', '', array('max_length' => 800, 'scope' => 'admin', 'search_terms' => 'dashboard instructions help admin notice')),
            'content.portal.student_help' => self::base('content.portal.student_help', $s, 'Student dashboard help', 'راهنمای داشبورد هنرجو', 'Short help text for the student portal.', 'متن راهنمای کوتاه پرتال هنرجو.', 'textarea', '', array('max_length' => 600, 'scope' => 'student')),
            'content.portal.teacher_help' => self::base('content.portal.teacher_help', $s, 'Teacher dashboard help', 'راهنمای داشبورد مدرس', 'Short help text for the teacher portal.', 'متن راهنمای کوتاه پرتال مدرس.', 'textarea', '', array('max_length' => 600, 'scope' => 'teacher')),
            'content.portal.empty_state' => self::base('content.portal.empty_state', $s, 'Portal empty-state text', 'متن حالت خالی پرتال', 'Friendly empty-state message reused when a portal list has no rows.', 'پیام دوستانهٔ حالت خالی پرتال.', 'text', '', array('max_length' => 200, 'scope' => 'student')),
            'content.footer.note' => self::base('content.footer.note', $s, 'Footer note', 'یادداشت پابرگ', 'Optional public footer sentence.', 'جملهٔ اختیاری عمومی در پابرگ.', 'text', '', array('max_length' => 240)),
            'content.footer.contact_email' => self::base('content.footer.contact_email', $s, 'Public contact email', 'ایمیل تماس عمومی', 'Validated public support email for footer/contact presentation.', 'ایمیل پشتیبانی عمومی معتبر برای نمایش در پابرگ و تماس.', 'email', 'admin@delnavazan.com', array('max_length' => 190, 'sensitive' => true, 'requires_confirmation' => true)),
            'content.footer.contact_phone' => self::base('content.footer.contact_phone', $s, 'Public contact phone', 'تلفن تماس عمومی', 'Validated public phone number (digits, spaces, +, -).', 'شمارهٔ تماس عمومی معتبر (رقم، فاصله، + و -).', 'tel', '+61 413 413 004', array('max_length' => 32, 'sensitive' => true, 'requires_confirmation' => true)),
            'content.footer.instagram_url' => self::base('content.footer.instagram_url', $s, 'Instagram URL', 'نشانی اینستاگرام', 'Validated https URL for the public Instagram link.', 'نشانی https معتبر برای پیوند عمومی اینستاگرام.', 'url', 'https://www.instagram.com/insta.delnavazan/', array('max_length' => 300, 'sensitive' => true, 'requires_confirmation' => true)),
            'content.seo.home_title' => self::base('content.seo.home_title', $s, 'Homepage SEO title', 'عنوان سئوی صفحهٔ اصلی', 'Optional document title for the public homepage.', 'عنوان اختیاری سند برای صفحهٔ اصلی عمومی.', 'text', '', array('max_length' => 160, 'search_terms' => 'seo metadata title')),
            'content.seo.home_description' => self::base('content.seo.home_description', $s, 'Homepage SEO description', 'توضیح سئوی صفحهٔ اصلی', 'Optional meta description for the public homepage.', 'توضیح متای اختیاری برای صفحهٔ اصلی عمومی.', 'textarea', '', array('max_length' => 320, 'search_terms' => 'seo metadata description')),
        );
    }

    private static function appearanceDefinitions(): array {
        $s = 'appearance';
        $color = array('max_length' => 7, 'scope' => 'public', 'effective_behavior' => 'immediate');
        return array(
            'appearance.color.primary' => self::base('appearance.color.primary', $s, 'Primary brand colour', 'رنگ اصلی برند', 'Primary action and brand colour token. Use a six-digit hex colour.', 'توکن رنگ اصلی اقدام و برند. رنگ شش‌رقمی هگز وارد کنید.', 'color', '#1e7b70', $color),
            'appearance.color.primary_hover' => self::base('appearance.color.primary_hover', $s, 'Primary hover colour', 'رنگ هاور اصلی', 'Hover colour paired with the primary action colour.', 'رنگ هاور متناسب با رنگ اصلی اقدام.', 'color', '#104a4d', $color),
            'appearance.color.background' => self::base('appearance.color.background', $s, 'Page background colour', 'رنگ پس‌زمینه صفحه', 'Public page background design token.', 'توکن رنگ پس‌زمینهٔ صفحهٔ عمومی.', 'color', '#fbf8f2', $color),
            'appearance.color.surface' => self::base('appearance.color.surface', $s, 'Surface colour', 'رنگ سطح', 'Secondary surface design token.', 'توکن رنگ سطح ثانویه.', 'color', '#f2ece1', $color),
            'appearance.color.text_primary' => self::base('appearance.color.text_primary', $s, 'Primary text colour', 'رنگ متن اصلی', 'Primary public text colour token.', 'توکن رنگ متن اصلی عمومی.', 'color', '#252726', $color),
            'appearance.color.accent' => self::base('appearance.color.accent', $s, 'Accent colour', 'رنگ تأکیدی', 'Accent colour token for editorial emphasis.', 'توکن رنگ تأکیدی برای تأکیدهای محتوایی.', 'color', '#a33e48', $color),
            'appearance.color.highlight' => self::base('appearance.color.highlight', $s, 'Highlight colour', 'رنگ برجسته', 'Highlight colour token for prices and highlights.', 'توکن رنگ برجسته برای قیمت‌ها و تأکیدها.', 'color', '#d4ab4f', $color),
            'appearance.typography.body' => self::base('appearance.typography.body', $s, 'Body typography', 'قلم متن', 'Predefined body font stack; no custom CSS or font upload.', 'قلم از پیش تعیین‌شدهٔ متن؛ بدون CSS سفارشی یا بارگذاری قلم.', 'select', 'vazirmatn', array('options' => array('vazirmatn' => 'Vazirmatn (default)', 'system' => 'System UI', 'tahoma' => 'Tahoma', 'serif' => 'Serif'), 'scope' => 'public')),
            'appearance.typography.display' => self::base('appearance.typography.display', $s, 'Display typography', 'قلم عنوان‌ها', 'Predefined heading font stack.', 'قلم از پیش تعیین‌شدهٔ عنوان‌ها.', 'select', 'vazirmatn', array('options' => array('vazirmatn' => 'Vazirmatn (default)', 'system' => 'System UI', 'serif' => 'Serif', 'display' => 'Display serif'), 'scope' => 'public')),
            'appearance.button.style' => self::base('appearance.button.style', $s, 'Button style', 'سبک دکمه', 'Predefined button treatment for public calls to action.', 'ظاهر از پیش تعیین‌شدهٔ دکمه‌های عمومی.', 'select', 'solid', array('options' => array('solid' => 'Solid (default)', 'outline' => 'Outline', 'soft' => 'Soft'), 'scope' => 'public')),
            'appearance.radius' => self::base('appearance.radius', $s, 'Corner rounding', 'گردی گوشه‌ها', 'Structured corner-radius scale.', 'مقیاس ساخت‌یافتهٔ گردی گوشه‌ها.', 'select', 'default', array('options' => array('default' => 'Default', 'compact' => 'Compact', 'rounded' => 'Rounded', 'square' => 'Square'))),
            'appearance.spacing' => self::base('appearance.spacing', $s, 'Component spacing', 'فاصلهٔ اجزا', 'Structured spacing scale for public components.', 'مقیاس ساخت‌یافتهٔ فاصلهٔ اجزای عمومی.', 'select', 'default', array('options' => array('default' => 'Default', 'compact' => 'Compact', 'spacious' => 'Spacious'), 'scope' => 'public')),
            'appearance.layout.container' => self::base('appearance.layout.container', $s, 'Container width', 'عرض قالب محتوا', 'Predefined public container width option.', 'گزینهٔ از پیش تعیین‌شدهٔ عرض قالب عمومی.', 'select', 'default', array('options' => array('default' => 'Default', 'wide' => 'Wide'), 'scope' => 'public')),
            'appearance.dashboard.density' => self::base('appearance.dashboard.density', $s, 'Dashboard density', 'تراکم داشبورد', 'Comfortable or compact spacing for the Academy Dashboard.', 'فاصلهٔ راحت یا فشرده برای داشبورد آکادمی.', 'select', 'comfortable', array('options' => array('comfortable' => 'Comfortable (default)', 'compact' => 'Compact'), 'scope' => 'admin')),
            'appearance.banner.style' => self::base('appearance.banner.style', $s, 'Announcement banner style', 'سبک بنر اطلاعیه', 'Default presentation style for public announcement banners.', 'سبک پیش‌فرض نمایش بنرهای اطلاعیهٔ عمومی.', 'select', 'notice', array('options' => array('notice' => 'Notice', 'info' => 'Information', 'warning' => 'Warning', 'maintenance' => 'Maintenance'), 'scope' => 'public')),
            'appearance.logo_attachment_id' => self::base('appearance.logo_attachment_id', $s, 'Brand logo attachment', 'پیوست لوگوی برند', 'Optional WordPress image attachment ID used as the public brand logo. Zero keeps the bundled theme logo. The value is checked against the media library before publication.', 'شناسهٔ پیوست تصویر وردپرس برای لوگوی عمومی برند. صفر یعنی لوگوی پیش‌فرض پوسته باقی می‌ماند. مقدار پیش از انتشار با کتابخانهٔ رسانه بررسی می‌شود.', 'integer', 0, array('min' => 0, 'max' => 4294967295, 'unit' => 'attachment id', 'scope' => 'public', 'sensitive' => true, 'requires_confirmation' => true, 'dependencies' => array('Must reference an image attachment in the WordPress media library.'), 'search_terms' => 'logo brand image appearance')),
            'appearance.approved_icon' => self::base('appearance.approved_icon', $s, 'Approved interface icon', 'آیکون تأییدشدهٔ رابط', 'Choose one reviewed inline icon from the approved set. Arbitrary SVG or icon upload is not allowed.', 'یک آیکون بازبینی‌شده از مجموعهٔ تأییدشده انتخاب کنید. بارگذاری SVG یا آیکون دلخواه مجاز نیست.', 'select', 'none', array('options' => array('none' => 'None', 'music' => 'Music', 'calendar' => 'Calendar', 'bell' => 'Bell', 'star' => 'Star', 'book' => 'Book'), 'scope' => 'public', 'search_terms' => 'icon appearance approved')),
        );
    }

    private static function policyDefinitions(): array {
        $s = 'policies';
        $base = array(
            'scope' => 'public',
            'effective_behavior' => 'immediate',
            'wording_only' => true,
            'max_length' => 1200,
            'dependencies' => array('Executable rules remain in their canonical policy service; this text does not change eligibility, pricing, cancellation, renewal or payment behaviour.'),
        );
        return array(
            'policy.cancellation.wording' => self::base('policy.cancellation.wording', $s, 'Cancellation wording', 'متن لغو', 'Customer-facing cancellation explanation. Executable cancellation outcome remains with the canonical cancellation authority.', 'توضیح لغو برای مشتری. نتیجهٔ اجرایی لغو همچنان در مرجع اصلی لغو تعیین می‌شود.', 'textarea', 'شرایط لغو و جبران جلسات بر اساس سیاست تأییدشدهٔ آموزشگاه و توافق ثبت‌نام شما اعمال می‌شود.', $base),
            'policy.replacement.wording' => self::base('policy.replacement.wording', $s, 'Replacement sessions wording', 'متن جلسات جبرانی', 'Wording about replacement sessions; the replacement entitlement rule is not editable here.', 'متن دربارهٔ جلسات جبرانی؛ قاعدهٔ حق جبران جلسه در اینجا ویرایش نمی‌شود.', 'textarea', 'جلسات جبرانی بر اساس قاعدهٔ رسمی آموزشگاه و وضعیت هر جلسه برنامه‌ریزی می‌شوند.', $base),
            'policy.renewal.wording' => self::base('policy.renewal.wording', $s, 'Renewal wording', 'متن تمدید', 'Wording about term renewal; renewal charging rules stay in the canonical policy.', 'متن دربارهٔ تمدید ترم؛ قواعد شارژ تمدید در سیاست اصلی می‌مانید.', 'textarea', 'تمدید ترم پس از پایان دورهٔ جاری و با هماهنگی با شما انجام می‌شود.', $base),
            'policy.payment_deadline.wording' => self::base('policy.payment_deadline.wording', $s, 'Payment deadline wording', 'متن مهلت پرداخت', 'Wording about payment deadlines; InstalmentDeadlinePolicy remains authoritative for dates.', 'متن دربارهٔ مهلت پرداخت؛ سیاست مهلت اقساط برای تاریخ‌ها مرجع است.', 'textarea', 'مهلت پرداخت هر قسط و شهریه بر اساس برنامهٔ پرداخت و زمان‌بندی رسمی اعلام می‌شود.', $base),
            'policy.booking_hold.wording' => self::base('policy.booking_hold.wording', $s, 'Booking hold wording', 'متن نگهداری ظرفیت رزرو', 'Wording about booking holds; hold creation, extension and expiry stay executable rules.', 'متن دربارهٔ نگهداری ظرفیت رزرو؛ ایجاد، تمدید و انقضای آن قاعدهٔ اجرایی است.', 'textarea', 'زمان نگهداری ظرفیت پس از پرداخت یا درخواست، طبق قاعدهٔ رسمی رزرو محاسبه می‌شود.', $base),
            'policy.intro_arrangement.wording' => self::base('policy.intro_arrangement.wording', $s, 'Introductory arrangement wording', 'متن قرار آشنایی', 'Wording about the introductory lesson arrangement; acceptance and continuation rules stay executable.', 'متن دربارهٔ قرار جلسهٔ آشنایی؛ قواعد پذیرش و ادامه اجرایی می‌مانند.', 'textarea', 'جلسهٔ آشنایی فرصتی برای آشنایی با مدرس و روش آموزش است و ادامهٔ کلاس پس از توافق شما آغاز می‌شود.', $base),
            'policy.term_duration.wording' => self::base('policy.term_duration.wording', $s, 'Term duration wording', 'متن مدت ترم', 'Wording about term length; session entitlements are owned by the canonical term authority.', 'متن دربارهٔ طول ترم؛ تعداد جلسات در مرجع اصلی ترم تعیین می‌شود.', 'textarea', 'هر ترم بر اساس برنامهٔ آموزشی رسمی و تعداد جلسات مقرر برگزار می‌شود.', $base),
            'policy.instalment.wording' => self::base('policy.instalment.wording', $s, 'Instalment wording', 'متن پرداخت اقساطی', 'Wording about instalments; eligibility and due dates are not changed by this text.', 'متن دربارهٔ پرداخت اقساطی؛ شرایط و تاریخ‌ها با این متن تغییر نمی‌کنند.', 'textarea', 'در صورت وجود گزینهٔ پرداخت اقساطی، مبلغ و تاریخ هر قسط در برنامهٔ پرداخت شما مشخص می‌شود.', $base),
        );
    }

    private static function businessDefinitions(): array {
        $s = 'business_parameters';
        return array(
            'business.reminder.intro_lead_minutes' => self::base('business.reminder.intro_lead_minutes', $s, 'Introductory lesson reminder lead time', 'زمان یادآوری کلاس آشنایی', 'How many minutes before an introductory lesson the reminder is dispatched.', 'چند دقیقه پیش از کلاس آشنایی یادآوری ارسال شود.', 'integer', 1440, array('min' => 5, 'max' => 10080, 'unit' => 'minutes', 'scope' => 'all', 'effective_behavior' => 'immediate', 'dependencies' => array('IntroReminderWorker uses this value; existing queued messages are not rewritten.'), 'search_terms' => 'reminder interval intro notification timing')),
            'business.reminder.lesson_lead_minutes' => self::base('business.reminder.lesson_lead_minutes', $s, 'Lesson reminder lead time', 'زمان یادآوری کلاس', 'How many minutes before a lesson the reminder is dispatched.', 'چند دقیقه پیش از کلاس یادآوری ارسال شود.', 'integer', 1440, array('min' => 5, 'max' => 10080, 'unit' => 'minutes', 'scope' => 'all', 'effective_behavior' => 'immediate', 'dependencies' => array('LessonReminderWorker uses this value for future reminder checks.'), 'search_terms' => 'reminder interval lesson notification timing')),
            'business.booking.offer_window' => self::base('business.booking.offer_window', $s, 'Booking offer window', 'بازهٔ پیشنهاد رزرو', 'Canonical offer window bounds (hours). Read-only here; update through the booking offer policy.', 'محدودهٔ رسمی زمان پیشنهاد رزرو (ساعت). اینجا فقط خواندنی است؛ از سیاست پیشنهاد رزرو تغییر دهید.', 'text', '4–24 hours (stop T−12h)', array('editable' => false, 'unit' => 'hours', 'scope' => 'booking', 'effective_behavior' => 'effective_date', 'managed_by' => 'BookingLeadTimePolicy', 'dependencies' => array('Managed by BookingLeadTimePolicy and its operator policy screen.'), 'search_terms' => 'booking expiry offer window scheduling')),
            'business.booking.unpaid_hold' => self::base('business.booking.unpaid_hold', $s, 'Unpaid hold and booking expiry', 'نگهداری ظرفیت بدون پرداخت', 'Canonical unpaid hold, teacher hold and expiry rules. Read-only here to avoid conflicting rules.', 'قواعد رسمی نگهداری بدون پرداخت و انقضا. اینجا فقط خواندنی است تا قاعدهٔ متناقض ایجاد نشود.', 'text', 'Managed by canonical booking hold authority', array('editable' => false, 'unit' => 'rule', 'scope' => 'booking', 'effective_behavior' => 'immediate', 'managed_by' => 'BookingHoldAuthority', 'dependencies' => array('Uses booking hold, teacher availability and payment expiry services.'))),
            'business.renewal.reminder_intervals' => self::base('business.renewal.reminder_intervals', $s, 'Renewal reminder intervals', 'بازه‌های یادآوری تمدید', 'Canonical renewal reminder milestones in days before/at due date.', 'نقاط رسمی یادآوری تمدید بر حسب روز پیش از سررسید.', 'text', '14, 7, 0 days', array('editable' => false, 'unit' => 'days', 'scope' => 'renewal', 'effective_behavior' => 'immediate', 'managed_by' => 'RenewalReminderWorker', 'dependencies' => array('Each milestone maps to its reviewed notification event key.'))),
            'business.payment.instalment_deadline' => self::base('business.payment.instalment_deadline', $s, 'Instalment payment deadline', 'مهلت پرداخت قسط', 'Canonical instalment and payment deadline calculation; read-only here.', 'محاسبهٔ رسمی مهلت قسط و پرداخت؛ اینجا فقط خواندنی است.', 'text', 'Managed by InstalmentDeadlinePolicy', array('editable' => false, 'unit' => 'rule', 'scope' => 'finance', 'effective_behavior' => 'effective_date', 'managed_by' => 'InstalmentDeadlinePolicy', 'dependencies' => array('Uses the launched payment plan and term schedule.'))),
            'business.scheduling.limits' => self::base('business.scheduling.limits', $s, 'Scheduling and availability limits', 'محدودیت‌های زمان‌بندی و دسترس‌پذیری', 'Canonical teacher availability, buffers and scheduling limits; read-only here.', 'محدودیت‌های رسمی دسترس‌پذیری، بافر و زمان‌بندی مدرس؛ اینجا فقط خواندنی است.', 'text', 'Managed by availability and scheduling policies', array('editable' => false, 'unit' => 'rule', 'scope' => 'scheduling', 'effective_behavior' => 'immediate', 'managed_by' => 'TeacherAvailabilityAuthority', 'dependencies' => array('Uses canonical lesson scheduling and availability override services.'))),
            'business.operations.thresholds' => self::base('business.operations.thresholds', $s, 'Operational thresholds', 'آستانه‌های عملیاتی', 'Canonical operational thresholds (attention, diagnostics and reconciliation); read-only here.', 'آستانه‌های رسمی عملیاتی (توجه، تشخیص و تطبیق)؛ اینجا فقط خواندنی است.', 'text', 'Managed by operational services', array('editable' => false, 'unit' => 'rule', 'scope' => 'operations', 'effective_behavior' => 'immediate', 'managed_by' => 'Operations', 'dependencies' => array('Owned by the relevant domain service.'))),
        );
    }

    private static function featureDefinitions(): array {
        $s = 'features';
        $base = array('scope' => 'all', 'effective_behavior' => 'immediate', 'sensitive' => false, 'requires_confirmation' => false, 'dependencies' => array('Never bypasses permissions, payments, security, booking or enrolment rules.'));
        return array(
            'feature.public_announcements' => self::base('feature.public_announcements', $s, 'Public announcement banners', 'بنرهای اطلاعیهٔ عمومی', 'Show scheduled public announcements on the public site.', 'نمایش اطلاعیه‌های زمان‌بندی‌شدهٔ عمومی در سایت.', 'boolean', true, $base + array('search_terms' => 'feature flag announcements')),
            'feature.portal_student_announcements' => self::base('feature.portal_student_announcements', $s, 'Student portal announcements', 'اطلاعیه‌های پرتال هنرجو', 'Allow active student announcements in the student portal.', 'اجازهٔ نمایش اطلاعیه‌های فعال هنرجو در پرتال هنرجو.', 'boolean', true, $base),
            'feature.portal_teacher_announcements' => self::base('feature.portal_teacher_announcements', $s, 'Teacher portal announcements', 'اطلاعیه‌های پرتال مدرس', 'Allow active teacher announcements in the teacher portal.', 'اجازهٔ نمایش اطلاعیه‌های فعال مدرس در پرتال مدرس.', 'boolean', true, $base),
            'feature.dashboard_instructions' => self::base('feature.dashboard_instructions', $s, 'Dashboard instructions notice', 'پیام راهنمای داشبورد', 'Show the configured dashboard instruction notice inside the Academy Dashboard.', 'نمایش پیام راهنمای تنظیم‌شده درون داشبورد آکادمی.', 'boolean', true, $base + array('scope' => 'admin')),
        );
    }

    private static function navigationDefinitions(): array {
        $s = 'navigation';
        $tabs = array(
            'overview' => array('Overview', 'نمای کلی', 10),
            'enrolments' => array('Enrolments', 'ثبت‌نام‌ها', 20),
            'students' => array('Students', 'هنرجویان', 30),
            'teachers' => array('Teachers', 'مدرس‌ها', 40),
            'notifications' => array('Notifications', 'اطلاع‌رسانی', 50),
            'finance' => array('Finance', 'مالی', 60),
            'crm' => array('CRM', 'ارتباط با هنرجو', 70),
            'configuration' => array('Configuration Centre', 'مرکز تنظیمات', 80),
            'settings' => array('Settings', 'تنظیمات', 90),
        );
        $defs = array();
        foreach ($tabs as $id => $meta) {
            list($en, $fa, $order) = $meta;
            $defs['navigation.admin.' . $id . '.label'] = self::base('navigation.admin.' . $id . '.label', $s, $en . ' navigation label', 'برچسب ناوبری ' . $fa, 'Visible label for the Academy Dashboard ' . $en . ' area.', 'برچسب نمایشی بخش ' . $fa . ' در داشبورد آکادمی.', 'text', $en, array('scope' => 'admin', 'max_length' => 60, 'search_terms' => 'navigation label menu ' . $id));
            $defs['navigation.admin.' . $id . '.order'] = self::base('navigation.admin.' . $id . '.order', $s, $en . ' navigation order', 'ترتیب ناوبری ' . $fa, 'Numeric ordering position (lower appears first).', 'جایگاه عددی ترتیب (عدد کمتر جلوتر نمایش داده می‌شود).', 'integer', $order, array('scope' => 'admin', 'min' => 1, 'max' => 999, 'unit' => 'position', 'search_terms' => 'navigation order sort ' . $id));
            $defs['navigation.admin.' . $id . '.visible'] = self::base('navigation.admin.' . $id . '.visible', $s, $en . ' navigation visibility', 'نمایش ناوبری ' . $fa, 'Show this destination in the primary Dashboard navigation. Hidden destinations remain authorized by their own capability checks and direct URLs.', 'نمایش این مقصد در ناوبری اصلی داشبورد. مقصد پنهان همچنان با بررسی مجوز خود و نشانی مستقیم در دسترس می‌ماند.', 'boolean', true, array('scope' => 'admin', 'search_terms' => 'navigation visibility hide ' . $id));
            $defs['navigation.admin.' . $id . '.audience'] = self::base('navigation.admin.' . $id . '.audience', $s, $en . ' navigation audience', 'مخاطب ناوبری ' . $fa, 'Presentation audience: all authorized administrators, or administrator role only. This is not an access control.', 'مخاطب نمایشی: همهٔ مدیران مجاز یا فقط نقش مدیر کل. این تنظیم کنترل دسترسی نیست.', 'select', 'all', array('scope' => 'admin', 'options' => array('all' => 'All authorized administrators', 'administrator' => 'Administrator role only'), 'search_terms' => 'navigation role audience ' . $id));
        }
        return $defs;
    }

    private static function translationDefinitions(): array {
        $s = 'translations';
        $terms = array(
            'common.announcement_label' => array('Announcement label', 'برچسب اطلاعیه', 'اطلاعیه', 'Announcement', ''),
            'common.dismiss_label' => array('Dismiss announcement label', 'برچسب بستن اطلاعیه', 'بستن اعلان', 'Dismiss announcement', ''),
            'ui.home_cta' => array('Homepage call-to-action', 'متن دکمهٔ اصلی', 'ثبت‌نام', 'Enrol', ''),
            'portal.student_help' => array('Student portal help title', 'عنوان راهنمای هنرجو', 'راهنمای هنرجو', 'Student help', ''),
            'portal.teacher_help' => array('Teacher portal help title', 'عنوان راهنمای مدرس', 'راهنمای مدرس', 'Teacher help', ''),
            'portal.welcome' => array('Portal welcome greeting', 'درود پرتال', 'درود {name}', 'Hello {name}', 'name'),
        );
        $defs = array();
        foreach ($terms as $term => $meta) {
            list($labelEn, $labelFa, $fa, $en, $placeholders) = $meta;
            foreach (array('fa', 'en') as $locale) {
                $key = 'translation.' . $term . '.' . $locale;
                $defs[$key] = self::base($key, $s, $labelEn . ' (' . strtoupper($locale) . ')', $labelFa . ' (' . ($locale === 'fa' ? 'فارسی' : 'انگلیسی') . ')', 'Editable ' . ($locale === 'fa' ? 'Persian' : 'English') . ' term for "' . $term . '". Placeholders must remain intact.', 'واژهٔ ' . ($locale === 'fa' ? 'فارسی' : 'انگلیسی') . ' قابل ویرایش برای «' . $term . '». متغیرها باید حفظ شوند.', 'text', $locale === 'fa' ? $fa : $en, array('max_length' => 180, 'scope' => 'all', 'search_terms' => 'translation i18n terminology ' . $term, 'placeholders' => $placeholders === '' ? array() : array($placeholders), 'fallback_key' => 'translation.' . $term . '.' . ($locale === 'fa' ? 'en' : 'fa')));
            }
        }
        return $defs;
    }

    private static function announcementDefinitions(): array {
        $defs = array();
        $defs['announcements.items'] = self::base('announcements.items', 'announcements', 'Scheduled announcements', 'اطلاعیه‌های زمان‌بندی‌شده', 'Up to 20 scheduled banners. Each item has a title, message, audience, optional dates, enabled state and presentation style.', 'حداکثر ۲۰ بنر زمان‌بندی‌شده. هر مورد عنوان، متن، مخاطب، تاریخ‌های اختیاری، وضعیت فعال و سبک نمایش دارد.', 'announcements', array(), array('max_length' => 20000, 'scope' => 'all', 'effective_behavior' => 'scheduled', 'search_terms' => 'announcement banner maintenance schedule notice'));
        return $defs;
    }
}
