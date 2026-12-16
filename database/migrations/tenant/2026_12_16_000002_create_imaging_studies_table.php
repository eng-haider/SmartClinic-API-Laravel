<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 3D Imaging: one row per uploaded CBCT scan of a patient, with its implant plan.
 *
 * The DICOM files are on the clinic's private disk (ImagingStudy::directory()),
 * never in MySQL. The patient foreign key RESTRICTs: patients are soft-deleted
 * in the app, and a hard delete must never silently drop medical records.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('imaging_studies')) {
            return;
        }

        Schema::create('imaging_studies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('name')->nullable();
            $table->string('status', 20)->default('uploading'); // uploading | ready
            $table->string('study_instance_uid', 128)->nullable();
            $table->string('modality', 16)->nullable();
            $table->date('study_date')->nullable();
            $table->unsignedInteger('files_count')->default(0);
            $table->unsignedBigInteger('total_size')->default(0);
            // The planner's plan (DenCT PlanData), stored as it was sent.
            $table->json('plan')->nullable();
            // Goes up by one per save; a save based on an older one is refused.
            $table->unsignedInteger('plan_revision')->default(0);
            $table->timestamp('plan_updated_at')->nullable();
            $table->unsignedBigInteger('plan_updated_by')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->foreign('patient_id')->references('id')->on('patients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imaging_studies');
    }
};
