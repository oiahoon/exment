<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Exceedone\Exment\Database\ExtendedBlueprint;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $schema = DB::connection()->getSchemaBuilder();

        $schema->blueprintResolver(function ($table, $callback) {
            return new ExtendedBlueprint($table, $callback);
        });

        if (!\Schema::hasTable('ai_prompt_templates')) {
            $schema->create('ai_prompt_templates', function (ExtendedBlueprint $table) {
                $table->increments('id');
                // context this template applies to (currently only 'chart')
                $table->string('context_type', 40)->default('chart')->index();
                $table->string('template_name');
                $table->text('description')->nullable();
                // the system-prompt body, may contain {{FOCUSED_CHART}} / {{VIEWS_CATALOGUE}} placeholders
                $table->longText('body');
                // only one active template per context_type is used at runtime
                $table->boolean('active')->default(true)->index();
                $table->timestamps();
                $table->timeusers();
            });

            // Seed the built-in default as an editable, active row so the screen is not
            // empty on first load. Body is pulled from the model so it stays identical to
            // the runtime fallback (AiPromptTemplate::defaultBody). timeusers columns are
            // nullable, so omitting them at migrate time (no logged-in user) is fine.
            DB::table('ai_prompt_templates')->insert([
                'context_type'  => 'chart',
                'template_name' => 'Default (chart)',
                'description'   => 'Built-in default prompt for per-chart AI analysis. Edit to tune the AI behaviour.',
                'body'          => \Exceedone\Exment\Model\AiPromptTemplate::defaultBody('chart'),
                'active'        => true,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_prompt_templates');
    }
};
