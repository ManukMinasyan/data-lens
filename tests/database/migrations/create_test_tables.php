<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        // Create tenants table for multi-tenant testing
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        // Add tenant_id to users table if it doesn't exist
        if (! Schema::hasColumn('users', 'tenant_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            });
        }

        // Add deleted_at to users table if it doesn't exist (for soft deletes)
        if (! Schema::hasColumn('users', 'deleted_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        if (! Schema::hasColumn('custom_reports', 'deleted_at')) {
            Schema::table('custom_reports', function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        // Add tenant_id to custom_reports table if it doesn't exist
        if (! Schema::hasColumn('custom_reports', 'tenant_id')) {
            Schema::table('custom_reports', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable()->after('creator_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            });
        }

        // Add tenant_id to custom_report_user, as apps that record each share's tenant do
        if (! Schema::hasColumn('custom_report_user', 'tenant_id')) {
            Schema::table('custom_report_user', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable();
            });
        }

        // Add tenant_id to custom_report_schedules table if it doesn't exist
        if (! Schema::hasColumn('custom_report_schedules', 'tenant_id')) {
            Schema::table('custom_report_schedules', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable()->after('creator_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            });
        }

        // Create orders table
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->decimal('total', 10, 2)->default(0);
            $table->string('status')->default('pending');
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
        });

        // Create order_items table
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('name');
            $table->integer('quantity')->default(1);
            $table->decimal('price', 10, 2)->default(0);
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
        });

        // Create countries table
        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->timestamps();
        });

        // Add country_id to users table if it doesn't exist
        if (! Schema::hasColumn('users', 'country_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('country_id')->nullable()->constrained();
            });
        }

        // dob column intentionally has a name that does NOT match
        // FilterTypeResolver::guessTypeFromFieldName() patterns, so qualified-name
        // resolution falls through to TEXT — required to reproduce the
        // RelationshipExpression silent-drop bug.
        if (! Schema::hasColumn('users', 'dob')) {
            Schema::table('users', function (Blueprint $table) {
                $table->date('dob')->nullable();
            });
        }

        // weight is similarly chosen — it matches no pattern in
        // guessTypeFromFieldName(), so the qualified-name bug manifests for
        // number operators as well as date operators.
        if (! Schema::hasColumn('users', 'weight')) {
            Schema::table('users', function (Blueprint $table) {
                $table->decimal('weight', 8, 2)->nullable();
            });
        }

        // Create posts table
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('content');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
        });

        // Create tickets table (int-backed enum stored in a tinyint column)
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('subject')->default('');
            $table->tinyInteger('priority')->default(1);
            $table->boolean('is_open')->default(true);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamps();
        });

        // Create Laravel notifications table for tests that send notifications
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }

        // Create morph-target fixtures for MorphTo support tests
        if (! Schema::hasTable('payable_target_a')) {
            Schema::create('payable_target_a', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payable_target_b')) {
            Schema::create('payable_target_b', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('website')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contacts')) {
            Schema::create('contacts', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payables')) {
            Schema::create('payables', function (Blueprint $table) {
                $table->id();
                $table->decimal('amount', 10, 2)->default(0);
                $table->nullableMorphs('payeeable');
                $table->timestamps();
            });
        }

    }
};
