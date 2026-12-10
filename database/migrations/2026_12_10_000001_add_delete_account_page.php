<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Public page /delete-account: how a customer deletes the account and what happens to the data.
 * Google Play and the App Store ask for this link. The team edits the text in Admin → Content → Pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('pages')->where('slug', 'delete-account')->exists()) {
            return;
        }

        DB::table('pages')->insert([
            'slug' => 'delete-account',
            'title_ar' => 'حذف الحساب',
            'title_en' => 'Delete your account',
            'body_ar' => <<<'HTML'
<p>يمكنك حذف حسابك في فرة وبياناتك في أي وقت.</p>
<h2>الحذف من التطبيق</h2>
<ol>
<li>افتح تطبيق فرة وسجّل الدخول.</li>
<li>اذهب إلى «حسابي» ثم «ملفي الشخصي».</li>
<li>اضغط «حذف الحساب» وأكّد.</li>
</ol>
<p>لا يُحذف الحساب وعندك حجز قادم، أو طلب لم يُدفع، أو استرداد قيد التنفيذ، أو رصيد في المحفظة: أنهِ ذلك أولاً ثم احذف.</p>
<h2>إن لم تستطع فتح التطبيق</h2>
<p>راسلنا من صفحة <a href="/contact">تواصل معنا</a> من رقم الجوال المسجّل في الحساب، ونحذفه خلال 7 أيام عمل بعد التحقق من أنك صاحبه.</p>
<h2>ما الذي يُحذف</h2>
<ul>
<li>اسمك ورقم جوالك وبريدك وتاريخ ميلادك وجنسك.</li>
<li>المفضلة والإشعارات ورموز الأجهزة وجلسات الدخول.</li>
</ul>
<h2>ما الذي نحتفظ به</h2>
<p>الفواتير وسجلات الدفع والاسترداد التي يُلزمنا النظام بحفظها (أنظمة الزكاة والضريبة والجمارك) تبقى للمدة النظامية دون ربطها باسمك أو جوالك، ثم تُحذف.</p>
<p>للتفاصيل اقرأ <a href="/privacy">سياسة الخصوصية</a>.</p>
HTML,
            'body_en' => <<<'HTML'
<p>You can delete your Farah account and your data at any time.</p>
<h2>Delete it from the app</h2>
<ol>
<li>Open the Farah app and sign in.</li>
<li>Go to "Account", then "My profile".</li>
<li>Tap "Delete account" and confirm.</li>
</ol>
<p>An account with an upcoming booking, an unpaid order, a refund in progress or a wallet balance is not deleted: settle these first, then delete.</p>
<h2>If you cannot open the app</h2>
<p>Write to us from the <a href="/contact">Contact</a> page using the mobile number registered on the account. We delete it within 7 working days after checking that the account is yours.</p>
<h2>What is deleted</h2>
<ul>
<li>Your name, mobile number, e-mail, date of birth and gender.</li>
<li>Favourites, notifications, device tokens and sign-in sessions.</li>
</ul>
<h2>What we keep</h2>
<p>Invoices and payment and refund records that the law requires us to keep (ZATCA rules) stay for the legal period without your name or mobile number, and are then deleted.</p>
<p>For details read the <a href="/privacy">Privacy policy</a>.</p>
HTML,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The page stays: it may have been edited since.
    }
};
