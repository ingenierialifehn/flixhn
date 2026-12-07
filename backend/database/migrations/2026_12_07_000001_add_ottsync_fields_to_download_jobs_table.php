<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('download_jobs')) {
            Schema::create('download_jobs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('title_id')->constrained('titles')->cascadeOnDelete();
                $table->enum('status', ['QUEUED', 'DOWNLOADING', 'PROCESSING', 'READY', 'ERROR', 'CANCELLED'])->default('QUEUED');
                $table->float('progress')->default(0.0);
                $table->text('download_url');
                $table->string('local_path', 500)->nullable();
                $table->string('hls_path', 500)->nullable();
                $table->unsignedBigInteger('bytes_downloaded')->default(0);
                $table->unsignedBigInteger('total_bytes')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->index('status');
                $table->index('created_at');
            });

            return;
        }

        Schema::table('download_jobs', function (Blueprint $table) {
            // Nuevas columnas para el flujo de descargas multimedia OTTSync
            if (!Schema::hasColumn('download_jobs', 'download_url')) {
                $column = $table->text('download_url')->nullable();
                if (Schema::hasColumn('download_jobs', 'source_url')) {
                    $column->after('source_url');
                }
            }

            if (!Schema::hasColumn('download_jobs', 'local_path')) {
                $column = $table->string('local_path', 500)->nullable();
                if (Schema::hasColumn('download_jobs', 'storage_path')) {
                    $column->after('storage_path');
                }
            }

            if (!Schema::hasColumn('download_jobs', 'bytes_downloaded')) {
                $column = $table->unsignedBigInteger('bytes_downloaded')->default(0);
                if (Schema::hasColumn('download_jobs', 'downloaded_bytes')) {
                    $column->after('downloaded_bytes');
                }
            }

            // Ajustar tipos y nulabilidad solicitados manteniendo compatibilidad con el esquema actual
            if (Schema::hasColumn('download_jobs', 'progress')) {
                $table->float('progress')->default(0.0)->change();
            }

            if (Schema::hasColumn('download_jobs', 'total_bytes')) {
                $table->unsignedBigInteger('total_bytes')->nullable()->default(null)->change();
            }

            // Hacer opcionales columnas legacy de FlixGrab para permitir crear jobs solo con campos OTTSync
            if (Schema::hasColumn('download_jobs', 'content_id')) {
                $table->string('content_id', 100)->nullable()->change();
            }

            if (Schema::hasColumn('download_jobs', 'title')) {
                $table->string('title', 255)->nullable()->change();
            }

            if (Schema::hasColumn('download_jobs', 'source_url')) {
                $table->text('source_url')->nullable()->change();
            }

            if (Schema::hasColumn('download_jobs', 'storage_path')) {
                $table->string('storage_path', 500)->nullable()->change();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('download_jobs')) {
            return;
        }

        Schema::table('download_jobs', function (Blueprint $table) {
            $columnsToDrop = array_values(array_filter(
                ['download_url', 'local_path', 'bytes_downloaded'],
                fn (string $column) => Schema::hasColumn('download_jobs', $column)
            ));

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }

            if (Schema::hasColumn('download_jobs', 'progress')) {
                $table->decimal('progress', 5, 2)->default(0.00)->change();
            }
        });

        // Evitar errores en MySQL strict mode al restaurar total_bytes como NOT NULL
        if (Schema::hasColumn('download_jobs', 'total_bytes')) {
            DB::table('download_jobs')->whereNull('total_bytes')->update(['total_bytes' => 0]);

            Schema::table('download_jobs', function (Blueprint $table) {
                $table->unsignedBigInteger('total_bytes')->default(0)->nullable(false)->change();
            });
        }
    }
};
