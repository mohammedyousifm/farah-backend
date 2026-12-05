<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The banks a provider picks from for payouts (instead of typing a name). Managed in the admin dashboard;
 * starts with the banks licensed in Saudi Arabia. providers.bank_name keeps the bank's Arabic name as text,
 * so settlements and their snapshots are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 100)->unique();
            $table->string('name_en', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $banks = [
            ['البنك الأهلي السعودي', 'Saudi National Bank (SNB)'],
            ['مصرف الراجحي', 'Al Rajhi Bank'],
            ['بنك الرياض', 'Riyad Bank'],
            ['البنك السعودي الأول (ساب)', 'Saudi Awwal Bank (SAB)'],
            ['البنك العربي الوطني', 'Arab National Bank'],
            ['البنك السعودي الفرنسي', 'Banque Saudi Fransi'],
            ['مصرف الإنماء', 'Alinma Bank'],
            ['بنك البلاد', 'Bank Albilad'],
            ['بنك الجزيرة', 'Bank AlJazira'],
            ['البنك السعودي للاستثمار', 'Saudi Investment Bank'],
            ['بنك الخليج الدولي - السعودية', 'Gulf International Bank - Saudi Arabia'],
            ['بنك إس تي سي', 'STC Bank'],
            ['بنك دال ثلاثمائة وستون (D360)', 'D360 Bank'],
            ['بنك فيجن', 'Vision Bank'],
        ];

        foreach ($banks as $i => [$ar, $en]) {
            DB::table('banks')->insert([
                'name_ar' => $ar, 'name_en' => $en, 'is_active' => true, 'sort_order' => $i + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('banks');
    }
};
