<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * First real text for the four static pages (terms, privacy, refund policy, about). Only a page that still
 * holds the seeded placeholder sentence is filled: anything the team already wrote in Admin → Content → Pages
 * is left alone. The team edits these texts from the same screen afterwards.
 */
return new class extends Migration
{
    private const PLACEHOLDER_AR = 'يُحدَّث هذا المحتوى من لوحة الإدارة';

    private const PLACEHOLDER_EN = 'Edit this content from Admin';

    public function up(): void
    {
        foreach ($this->pages() as $slug => [$ar, $en]) {
            DB::table('pages')->where('slug', $slug)->where('body_ar', 'like', '%'.self::PLACEHOLDER_AR.'%')
                ->update(['body_ar' => $ar, 'updated_at' => now()]);
            DB::table('pages')->where('slug', $slug)->where('body_en', 'like', '%'.self::PLACEHOLDER_EN.'%')
                ->update(['body_en' => $en, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // The texts stay: they may have been edited since.
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function pages(): array
    {
        return [
            'terms' => [<<<'HTML'
<p>مرحباً بك في فرة. باستخدامك التطبيق أو الموقع أو لوحة مقدّمي الخدمة فأنت توافق على هذه الشروط. إن لم توافق عليها فلا تستخدم الخدمة.</p>
<h2>1. من نحن</h2>
<p>فرة منصّة لحجز أماكن الألعاب والترفيه بالساعة، تشغّلها شركة فرة ترفيه (سجل تجاري 7055573906، الرقم الضريبي 315159859900003) ومقرّها الرياض. نربط العميل بالمتجر الذي يقدّم النشاط، ونستلم الدفع ونصدر الفاتورة.</p>
<h2>2. الحساب</h2>
<ul>
<li>تسجّل برقم جوالك وتؤكّده برمز تحقق. أنت مسؤول عن كل ما يجري من حسابك.</li>
<li>يجب أن تكون بياناتك صحيحة، وأن يكون عمرك 18 سنة أو أن تستخدم الخدمة بموافقة وليّ أمرك.</li>
<li>يحق لنا إيقاف أي حساب يسيء استخدام الخدمة أو يخالف هذه الشروط.</li>
</ul>
<h2>3. الحجز والدفع</h2>
<ul>
<li>الأسعار بالريال السعودي وتشمل ضريبة القيمة المضافة.</li>
<li>عند إنشاء الطلب يُحجز الموعد لك مدة محدودة تظهر في صفحة الدفع. إن لم يكتمل الدفع خلالها يُلغى الطلب ويُتاح الموعد لغيرك.</li>
<li>يتأكد الحجز بعد نجاح الدفع، ويصلك رمز الحجز الذي تبرزه عند الحضور.</li>
<li>الدفع يتم عبر بوابة دفع مرخّصة، ولا نحتفظ ببيانات بطاقتك.</li>
</ul>
<h2>4. الحضور</h2>
<ul>
<li>احضر في موعدك. الوقت المحجوز يبدأ وينتهي في ساعته المحددة ولو تأخرت.</li>
<li>التزم بتعليمات المتجر وشروطه المعلنة، مثل العمر الأدنى والفئة المسموح بها.</li>
<li>المتجر مسؤول عن تقديم النشاط وسلامة المكان والأجهزة.</li>
</ul>
<h2>5. الإلغاء والاسترداد</h2>
<p>تُطبّق <a href="/refund-policy">سياسة الاسترداد</a>، وهي جزء من هذه الشروط.</p>
<h2>6. التقييمات والمحتوى</h2>
<p>تقييمك يجب أن يعبّر عن تجربة حقيقية وبألفاظ لائقة. يحق لنا إخفاء أي تقييم مسيء أو مضلّل.</p>
<h2>7. مقدّمو الخدمة</h2>
<p>يلتزم مقدّم الخدمة بصحة بياناته ومستنداته، وبتقديم ما يعرضه بالسعر والوقت المعلنين، وبالشروط الخاصة بمقدّمي الخدمة والباقة التي يختارها.</p>
<h2>8. المسؤولية</h2>
<p>نبذل جهدنا لتعمل الخدمة بلا انقطاع، ولا نضمن خلوّها من الأعطال. مسؤوليتنا عن أي حجز لا تتجاوز المبلغ المدفوع فيه.</p>
<h2>9. تعديل الشروط</h2>
<p>قد نحدّث هذه الشروط، وننشر النسخة الجديدة في هذه الصفحة. استمرارك في استخدام الخدمة بعد النشر يعني موافقتك عليها.</p>
<h2>10. القانون والتواصل</h2>
<p>تخضع هذه الشروط لأنظمة المملكة العربية السعودية. لأي استفسار راسلنا من صفحة «تواصل معنا».</p>
HTML, <<<'HTML'
<p>Welcome to Farah. By using the app, the website or the provider panel you agree to these terms. If you do not agree, do not use the service.</p>
<h2>1. Who we are</h2>
<p>Farah is a platform for booking game and entertainment venues by the hour, run by Farah Tarfiyah Company (CR 7055573906, VAT 315159859900003), Riyadh. We connect the customer with the store that offers the activity, take the payment and issue the invoice.</p>
<h2>2. Your account</h2>
<ul>
<li>You sign up with your mobile number and confirm it with a code. You are responsible for what happens in your account.</li>
<li>Your details must be correct, and you must be 18 or use the service with your guardian's consent.</li>
<li>We may suspend an account that misuses the service or breaks these terms.</li>
</ul>
<h2>3. Booking and payment</h2>
<ul>
<li>Prices are in Saudi riyals and include VAT.</li>
<li>When you create an order the time is held for you for a limited period shown on the payment page. If payment is not completed in that period the order is cancelled and the time is offered to others.</li>
<li>A booking is confirmed after a successful payment, and you receive the booking code to show on arrival.</li>
<li>Payment goes through a licensed payment gateway; we do not keep your card details.</li>
</ul>
<h2>4. Attendance</h2>
<ul>
<li>Arrive on time. The booked time starts and ends at its set hours even if you are late.</li>
<li>Follow the store's instructions and its stated conditions, such as minimum age and audience.</li>
<li>The store is responsible for providing the activity and for the safety of the place and equipment.</li>
</ul>
<h2>5. Cancellation and refunds</h2>
<p>The <a href="/refund-policy">Refund Policy</a> applies and is part of these terms.</p>
<h2>6. Reviews and content</h2>
<p>Your review must reflect a real experience in decent language. We may hide any abusive or misleading review.</p>
<h2>7. Providers</h2>
<p>A provider must keep its details and documents correct, deliver what it lists at the stated price and time, and follow the provider conditions and the plan it chooses.</p>
<h2>8. Liability</h2>
<p>We work to keep the service running without interruption but do not guarantee it is free of faults. Our liability for any booking does not exceed the amount paid for it.</p>
<h2>9. Changes</h2>
<p>We may update these terms and publish the new version on this page. Using the service after that means you accept it.</p>
<h2>10. Law and contact</h2>
<p>These terms are governed by the laws of the Kingdom of Saudi Arabia. For any question, write to us from the Contact page.</p>
HTML],

            'privacy' => [<<<'HTML'
<p>توضّح هذه السياسة ما نجمعه من بياناتك في فرة ولماذا، وما حقوقك عليها، وفق نظام حماية البيانات الشخصية في المملكة العربية السعودية.</p>
<h2>1. ما نجمعه</h2>
<ul>
<li><strong>بيانات الحساب:</strong> الاسم، رقم الجوال، والبريد الإلكتروني إن أضفته.</li>
<li><strong>بيانات الحجز:</strong> المتجر والنشاط والموعد والمبلغ، وتقييماتك وشكاواك.</li>
<li><strong>بيانات الدفع:</strong> نتيجة العملية ورقمها المرجعي ونوع البطاقة. رقم بطاقتك يبقى عند بوابة الدفع ولا يصل إلينا.</li>
<li><strong>بيانات الجهاز:</strong> نوع الجهاز، رمز الإشعارات، وموقعك التقريبي إن سمحت به لعرض الأماكن القريبة.</li>
<li><strong>مقدّمو الخدمة:</strong> بيانات المنشأة والسجل التجاري والمستندات والحساب البنكي.</li>
</ul>
<h2>2. لماذا نستخدمها</h2>
<ul>
<li>إنشاء حسابك وتنفيذ حجزك وإصدار فاتورتك.</li>
<li>إرسال رموز التحقق وإشعارات الحجز والدفع.</li>
<li>الدعم ومعالجة الشكاوى وطلبات الاسترداد.</li>
<li>منع الاحتيال وتحسين الخدمة والوفاء بالالتزامات النظامية.</li>
</ul>
<h2>3. مع من نشاركها</h2>
<ul>
<li>المتجر الذي حجزت عنده: اسمك ورقم جوالك وتفاصيل الحجز فقط.</li>
<li>مزوّدو الخدمات الذين نعتمد عليهم: بوابة الدفع، الرسائل النصية والبريد، والاستضافة.</li>
<li>الجهات الرسمية متى ألزمنا النظام بذلك.</li>
</ul>
<p>لا نبيع بياناتك لأي طرف.</p>
<h2>4. مدة الحفظ</h2>
<p>نحتفظ ببياناتك ما دام حسابك قائماً. بعد حذف الحساب نحذف بياناتك الشخصية، ونُبقي ما تُلزمنا الأنظمة بحفظه مثل الفواتير والسجلات المالية للمدة النظامية.</p>
<h2>5. حقوقك</h2>
<ul>
<li>الاطلاع على بياناتك وتصحيحها من صفحة حسابك.</li>
<li>حذف حسابك من التطبيق متى لم يكن لديك حجز قادم أو طلب قيد المعالجة.</li>
<li>إيقاف الإشعارات والسماح بالموقع من إعدادات جهازك.</li>
</ul>
<h2>6. الحماية</h2>
<p>ننقل البيانات عبر اتصال مشفّر، ونقصر الوصول إليها على من يحتاجها لعمله.</p>
<h2>7. التحديث والتواصل</h2>
<p>قد نحدّث هذه السياسة وننشر التعديل في هذه الصفحة. لأي طلب يخص بياناتك راسلنا من صفحة «تواصل معنا».</p>
HTML, <<<'HTML'
<p>This policy explains what data Farah collects, why, and your rights over it, in line with the Personal Data Protection Law of the Kingdom of Saudi Arabia.</p>
<h2>1. What we collect</h2>
<ul>
<li><strong>Account data:</strong> name, mobile number, and e-mail if you add it.</li>
<li><strong>Booking data:</strong> store, activity, time and amount, plus your reviews and complaints.</li>
<li><strong>Payment data:</strong> the result, reference number and card type. Your card number stays with the payment gateway and never reaches us.</li>
<li><strong>Device data:</strong> device type, notification token, and approximate location if you allow it, to show nearby places.</li>
<li><strong>Providers:</strong> business details, commercial register, documents and bank account.</li>
</ul>
<h2>2. Why we use it</h2>
<ul>
<li>To create your account, carry out your booking and issue your invoice.</li>
<li>To send verification codes and booking and payment notifications.</li>
<li>For support, complaints and refund requests.</li>
<li>To prevent fraud, improve the service and meet legal obligations.</li>
</ul>
<h2>3. Who we share it with</h2>
<ul>
<li>The store you booked with: your name, mobile number and booking details only.</li>
<li>Service providers we rely on: the payment gateway, SMS and e-mail, and hosting.</li>
<li>Authorities when the law requires it.</li>
</ul>
<p>We do not sell your data to anyone.</p>
<h2>4. How long we keep it</h2>
<p>We keep your data while your account exists. After you delete the account we delete your personal data and keep what the law requires, such as invoices and financial records, for the legal period.</p>
<h2>5. Your rights</h2>
<ul>
<li>See and correct your data from your account page.</li>
<li>Delete your account from the app when you have no upcoming booking or request in progress.</li>
<li>Turn off notifications and location from your device settings.</li>
</ul>
<h2>6. Protection</h2>
<p>Data travels over an encrypted connection, and access is limited to those who need it for their work.</p>
<h2>7. Updates and contact</h2>
<p>We may update this policy and publish the change on this page. For any request about your data, write to us from the Contact page.</p>
HTML],

            'refund-policy' => [<<<'HTML'
<p>توضّح هذه السياسة متى يمكنك استرداد مبلغ حجزك في فرة وكيف يصلك.</p>
<h2>1. قبل الدفع</h2>
<p>الطلب الذي لم يُدفع لا يُخصم عنه شيء. يمكنك التراجع عنه، أو تركه فيُلغى تلقائياً عند انتهاء مهلة الدفع.</p>
<h2>2. بعد الدفع</h2>
<ul>
<li>لكل متجر سياسة استرداد تظهر في صفحته قبل الحجز: مرنة، متوسطة، صارمة، أو بلا استرداد.</li>
<li>نسبة الاسترداد تعتمد على الوقت المتبقي حتى موعد الحجز. كلما طلبت أبكر كانت النسبة أعلى.</li>
<li>قبل أن تؤكد طلب الاسترداد يعرض لك التطبيق المبلغ الذي سيعود إليك بالضبط.</li>
<li>يمكنك استرداد حجز واحد من طلب فيه أكثر من حجز.</li>
</ul>
<h2>3. طريقة الطلب</h2>
<p>افتح الطلب في التطبيق واختر «طلب استرداد». يراجع فريق فرة الطلب ويصلك إشعار بالنتيجة.</p>
<h2>4. أين يصل المبلغ</h2>
<p>يُضاف المبلغ المسترد إلى محفظتك في فرة، وتستخدمه في أي حجز قادم. المبالغ المخصومة بالخطأ أو المكررة تُعاد إلى وسيلة الدفع نفسها، وقد يستغرق ظهورها من 3 إلى 14 يوم عمل حسب البنك.</p>
<h2>5. إذا كان السبب من المتجر</h2>
<p>إن أُغلق المتجر في موعدك أو لم يُقدَّم النشاط الذي حجزته، فلك استرداد كامل المبلغ. افتح شكوى من صفحة الطلب وسنعالجها.</p>
<h2>6. ما لا يُسترد</h2>
<ul>
<li>الحجز الذي انتهى موعده دون حضور.</li>
<li>الحجز الذي سُجّل حضوره.</li>
</ul>
<h2>7. التواصل</h2>
<p>لأي استفسار عن استرداد راسلنا من صفحة «تواصل معنا» واذكر رقم الطلب.</p>
HTML, <<<'HTML'
<p>This policy explains when you can get the amount of a Farah booking back and how it reaches you.</p>
<h2>1. Before payment</h2>
<p>Nothing is charged for an unpaid order. You can withdraw it, or leave it and it is cancelled automatically when the payment period ends.</p>
<h2>2. After payment</h2>
<ul>
<li>Each store has a refund policy shown on its page before you book: flexible, moderate, strict, or no refund.</li>
<li>The refund percentage depends on the time left before the booking. The earlier you ask, the higher it is.</li>
<li>Before you confirm a refund request, the app shows the exact amount you will get back.</li>
<li>You can refund one booking of an order that has several.</li>
</ul>
<h2>3. How to ask</h2>
<p>Open the order in the app and choose "Request refund". The Farah team reviews the request and you are notified of the result.</p>
<h2>4. Where the money goes</h2>
<p>The refunded amount is added to your Farah wallet, to use on any later booking. Amounts charged by mistake or twice go back to the same payment method, and may take 3 to 14 business days to appear depending on the bank.</p>
<h2>5. When the store is the cause</h2>
<p>If the store was closed at your time or did not provide the activity you booked, you are entitled to a full refund. Open a complaint from the order page and we will handle it.</p>
<h2>6. Not refundable</h2>
<ul>
<li>A booking whose time passed without attendance.</li>
<li>A booking that was checked in.</li>
</ul>
<h2>7. Contact</h2>
<p>For any refund question, write to us from the Contact page and mention the order number.</p>
HTML],

            'about' => [<<<'HTML'
<p>فرة منصّة سعودية لحجز أماكن الألعاب والترفيه بالساعة: بلياردو، بولينج، غرف بلايستيشن، بادل، كارتنج، غرف هروب وغيرها.</p>
<h2>ماذا نقدّم</h2>
<ul>
<li><strong>للعميل:</strong> ترى الأوقات المتاحة فعلاً، تحجز الطاولة أو الغرفة التي تريد، تدفع من جوالك، وتحضر برمز الحجز دون انتظار.</li>
<li><strong>لصاحب المتجر:</strong> لوحة واحدة لجدول الحجوزات وتسجيل الحضور والمبيعات والتسويات، وعملاء جدد يصلون إليك من التطبيق.</li>
</ul>
<h2>كيف يعمل</h2>
<ol>
<li>اختر النشاط والمكان.</li>
<li>اختر الوقت وادفع.</li>
<li>احضر وأبرز رمز الحجز.</li>
</ol>
<h2>من نحن</h2>
<p>تشغّل المنصّة شركة فرة ترفيه، شركة ذات مسؤولية محدودة مقرّها الرياض، سجل تجاري 7055573906، الرقم الضريبي 315159859900003.</p>
<p>عندك متجر ألعاب؟ <a href="/provider/register">سجّل متجرك</a> وابدأ باستقبال الحجوزات.</p>
HTML, <<<'HTML'
<p>Farah is a Saudi platform for booking game and entertainment venues by the hour: billiards, bowling, PlayStation rooms, padel, karting, escape rooms and more.</p>
<h2>What we offer</h2>
<ul>
<li><strong>For customers:</strong> see the times that are really free, book the table or room you want, pay from your phone, and walk in with your booking code.</li>
<li><strong>For store owners:</strong> one panel for the booking schedule, check-in, sales and settlements, and new customers reaching you from the app.</li>
</ul>
<h2>How it works</h2>
<ol>
<li>Choose the activity and the place.</li>
<li>Choose the time and pay.</li>
<li>Arrive and show your booking code.</li>
</ol>
<h2>Who we are</h2>
<p>The platform is run by Farah Tarfiyah Company, a limited liability company based in Riyadh, CR 7055573906, VAT 315159859900003.</p>
<p>Own a game venue? <a href="/provider/register">Register your store</a> and start taking bookings.</p>
HTML],
        ];
    }
};
