<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {

        Schema::create('product_activity_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();

            // user_id می‌تونه null باشه (مثلا سیستم/seed)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // نوع عملیات: created | updated | deleted
            $table->string('action', 20);

            // نوع موجودیت: product | variant
            $table->string('subject_type', 20)->default('product');

            // عنوان فیلدهایی که تغییر کردن (مثل title, price, stock)
            $table->string('field')->nullable();

            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();

            // برای اینکه در نمایش بتونیم عنوان محصول رو حتی بعد از حذف داشته باشیم
            $table->string('product_title_snapshot')->nullable();
            $table->string('variant_label_snapshot')->nullable();

            // توضیح متنی خوانا برای UI
            $table->text('description')->nullable();

            // اطلاعات اضافی (ip, user_agent, payload کامل)
            $table->json('meta')->nullable();

            $table->timestamps();

            $table->index(['product_id', 'created_at']);
            $table->index(['action']);
            $table->index(['user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_activity_logs');
    }
};
