# SMS provider routing and SMS.ir activation

SMS is an independently enabled notification channel. It is never a fallback for WhatsApp or another SMS provider.

## Administrator configuration

Settings > Integrations > SMS exposes one saved routing choice for each destination group:

- Iranian mobile destinations (`+989` followed by nine digits): **SMS.ir**.
- All other destinations: **SMS.ir**.

SMS.ir is the only SMS provider. A legacy saved provider value is ignored and resolves to SMS.ir;
the only other accepted state is **Off**. Routing depends on the normalised destination number,
regardless of whether the recipient is a teacher or student. An unconfigured or unverified SMS.ir
binding leaves the route unavailable; it never substitutes WhatsApp or email.

## SMS.ir approved templates

SMS.ir carries event-owned SMS for Teacher notifications. The mapping is closed and tested in
`SmsIrTemplateRegistry` and shown in the notification editor's SMS tab. Every event-owned SMS uses
one reviewed template; there is no generic account-referral fallback, and an event without a mapped
template fails closed without sending free text or calling the provider.

| Registry key | Event | Body | Parameters |
|---|---|---|---|
| `teacher_new_booking` | `booking.new.teacher` | `دلنوازان: #NAME# عزیز`<br>`شما یک درخواست معارفه جدید برای #DATE# دارید. `<br>`delnavazan.com` | `NAME`, `DATE` |
| `teacher_coord_request` | `booking.coordination.teacher` | `دلنوازان:درخواستی برای  دریافت شده که با برنامه هیچ یک از مدرسان همخوانی ندارد. شما می توانید با مراجعه به حساب‌ کاربری خود این‌درخواست را مشاهده و در صورت امکان قبول‌کنید. `<br>`Delnavazan.com` | none |
| `teacher_intro_cancelled` | `booking.cancelled.teacher` | `دلنوازان: کلاس آشنایی #COURSE# با #STUDENT# در #WHEN# لغو شد.` | `COURSE`, `STUDENT`, `WHEN` |
| `teacher_class_cancelled` | `lesson.cancelled.teacher` | `دلنوازان: کلاس «#COURSE#» شما با #STUDENT# در #WHEN# لغو شد.` | `COURSE`, `STUDENT`, `WHEN` |
| `teacher_absence_notice` | `attendance.absence_reported.teacher` | `دلنوازان:هنرجو #NAME# برای‌کلاس #DATE# اعلام غیبت کرده است`<br>`Delnavazan.com` | `NAME`, `DATE` |
| `teacher_change_rejected` | `reschedule.change.rejected.teacher` | `دلنوازان: هنرجو زمان #WHEN# را رد کرد و تغییر زمان کلاس لغو شد.` | `WHEN` |
| `teacher_replacement_rejected` | `reschedule.replacement.rejected.teacher` | `دلنوازان: هنرجو زمان #WHEN# را رد کرد و جلسهٔ جبرانی لغو شد.` | `WHEN` |
| `teacher_onboarding_invitation` | `teacher.onboarding_invitation.teacher` | `درود #NAME# برای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان با رمز و لینک فرستاده شده به جیمیل شما حساب کاربری خود را تکمیل کنید` | `NAME` |
| `teacher_term_payment` | `post_intro.term_payment.teacher` | `دلنوازان:هنرجو #NAME# شهریه ترم جدید را پرداخت و کلاس ها در‌حساب‌کاربری قرار گرفت. `<br>`Delnavazan.com` | `NAME` |

The Teacher onboarding invitation SMS is notification-only. The one-time invitation code and claim
link are delivered only in the fixed invitation email and never appear in any SMS body. The
Teacher term-payment notice is queued once after the paid term's canonical lessons are persisted.

## SMS.ir readiness

1. Verify the SMS.ir account, sender/line, API endpoint, authentication and Iran delivery rules
   against current provider documentation.
2. Save the write-only API key, sender and endpoint under Integrations → SMS.ir.
3. Create each reviewed body in SMS.ir, then optionally save its provider template ID and a
   template endpoint. The settings fields are `template_<key>_id` for the nine keys above:
   `template_teacher_new_booking_id`, `template_teacher_coord_request_id`,
   `template_teacher_intro_cancelled_id`, `template_teacher_class_cancelled_id`,
   `template_teacher_absence_notice_id`, `template_teacher_change_rejected_id`,
   `template_teacher_replacement_rejected_id`, `template_teacher_onboarding_invitation_id` and
   `template_teacher_term_payment_id`. When an ID is present, that event's SMS uses the SMS.ir
   template endpoint with the uppercase parameters named in the body; when it is blank, the adapter
   sends the exact approved body through the bulk endpoint.
4. Run the explicit provider test and confirm a received message on an Iranian number.
5. Test overseas destinations through SMS.ir, provider unavailability, consent, suppression,
   retries and duplicate prevention.

SMS.ir never falls back to another SMS provider or to WhatsApp. A destination mapped to an
unconfigured SMS.ir binding stays unavailable until setup is completed; an administrator may
deliberately set the route to Off under Settings → Integrations → SMS.
