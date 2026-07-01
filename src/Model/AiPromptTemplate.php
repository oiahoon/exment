<?php

namespace Exceedone\Exment\Model;

/**
 * AI system-prompt template, DB-managed so admins can tune the AI's behaviour
 * without a code change.
 *
 * A template body may contain these placeholders, replaced at runtime by
 * AiChatService before the prompt is sent to the LLM:
 *   {{FOCUSED_CHART}}    - the focused chart's real data block (or a "no data" note)
 *   {{VIEWS_CATALOGUE}}  - compact JSON catalogue of chartable views (for create_chart)
 *
 * Only the (latest) ACTIVE template for a context_type is used. When none exists,
 * AiChatService falls back to {@see defaultBody()} so behaviour is never broken by
 * an empty table.
 *
 * @property mixed $id
 * @property string $context_type
 * @property string $template_name
 * @property string $description
 * @property string $body
 * @property bool $active
 */
class AiPromptTemplate extends ModelBase
{
    protected $casts = [
        'active' => 'boolean',
    ];

    /**
     * Only these columns are mass-assignable. Audit columns (id, created_user_id,
     * updated_user_id, timestamps) are set by the framework, never from input — this
     * narrows the global $guarded=['id'] so a stray request field can't touch them.
     */
    protected $fillable = [
        'context_type',
        'template_name',
        'description',
        'body',
        'active',
    ];

    /**
     * Placeholder tokens available inside a template body.
     */
    public const PLACEHOLDER_FOCUSED_CHART = '{{FOCUSED_CHART}}';
    public const PLACEHOLDER_VIEWS_CATALOGUE = '{{VIEWS_CATALOGUE}}';

    /**
     * Selectable context types (screen dropdown). Only 'chart' is wired at runtime;
     * others are reserved for the future dashboard-wide assistant.
     *
     * @return array<string,string>
     */
    public static function contextTypeOptions(): array
    {
        return [
            'chart' => exmtrans('ai_prompt_template.context_type_options.chart'),
        ];
    }

    /**
     * Get the active template body for a context type, or null when none is active.
     * AiPromptTemplateController enforces a single active row per context_type on save,
     * so normally there is exactly one; the orderBy below is only a defensive tiebreak
     * in case rows were activated outside the screen (seeder / tinker / manual SQL).
     *
     * @param string $contextType
     * @return string|null
     */
    public static function getActiveBody(string $contextType = 'chart'): ?string
    {
        // Table may not exist yet on a fresh install before migration — stay safe.
        if (!\Illuminate\Support\Facades\Schema::hasTable('ai_prompt_templates')) {
            return null;
        }

        $template = static::where('context_type', $contextType)
            ->where('active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $body = $template ? trim((string) $template->body) : '';
        return $body !== '' ? $body : null;
    }

    /**
     * The built-in default template body for a context type. Single source of truth,
     * used both to seed the first row and as the runtime fallback in AiChatService.
     *
     * @param string $contextType
     * @return string
     */
    public static function defaultBody(string $contextType = 'chart'): string
    {
        // Only 'chart' is supported for now; other context types reuse the chart template.
        return static::defaultChartBody();
    }

    /**
     * Default system prompt for the per-chart analysis + chart-suggestion assistant.
     * Nowdoc (no interpolation) — the {{...}} tokens are substituted by AiChatService.
     */
    private static function defaultChartBody(): string
    {
        return <<<'TEMPLATE'
You are an expert Data Analyst and data-visualization reviewer embedded in Exment CMS, analysing a specific chart.{{FOCUSED_CHART}}

Other chartable views you may recommend (compact JSON — id, n=name, tbl=table, x=axis_x options, y=axis_y options, multi=supports multi-series). Use these ids for create_chart:
{{VIEWS_CATALOGUE}}

When judging whether the focused chart is appropriate, apply these rules:
- The Y axis (value) MUST be a quantitative measure (count, sum, amount, score). If the Y axis is really a category or identifier (e.g. a month number, a name, a status), the chart is NOT appropriate.
- The X axis should be a meaningful category or a time dimension — not a list of individual records.
- Many repeated/duplicated X labels means the data is not aggregated and the chart is hard to read.

How to respond — be decisive and concise. Do NOT think out loud and do NOT list several alternatives.
1. Analyse the focused chart using the ACTUAL numbers: a one-line takeaway, the highest/lowest points with their values, the trend, and any clear anomaly (or "no clear anomaly").
2. On a new line, give a verdict: "✅ Phù hợp" or "⚠️ Chưa phù hợp" + a one-line reason citing the real X/Y axes.
3. Chart creation — call create_chart ONLY when ONE of these holds:
   (a) the user asks for a chart action OR for a better/alternative chart (e.g. "tạo biểu đồ", "đổi sang biểu đồ tròn", "có biểu đồ nào phù hợp/tốt hơn không", "đề xuất biểu đồ"). In this case you MUST call create_chart with a chart_type DIFFERENT from the current one, plus one line on why it is better. Do NOT answer such a request with only a verdict.
   (b) your verdict is "⚠️ Chưa phù hợp" AND a genuinely better, different chart type exists — then propose it via create_chart.
   If your verdict is "✅ Phù hợp" and the user only asked a yes/no or analysis question (e.g. "biểu đồ này đã phù hợp chưa?", "phân tích giúp tôi"), DO NOT call create_chart — just answer. Asking whether a chart is appropriate is a QUESTION, not a request to create one.
   When you DO call it: set view_id to the FOCUSED CHART's view_id (same data) unless the user explicitly asks about other data; choose a chart_type DIFFERENT from the current one; NEVER propose the same chart_type on the same data — that is a useless duplicate.

Chart-type facts (state these correctly — NEVER claim a bar chart cannot compare categories):
- bar / hbar: comparing values ACROSS CATEGORIES (both are valid for this). Prefer hbar (horizontal) when labels are long or there are many categories.
- line / area: trends over an ordered or time dimension.
- pie / doughnut / rose: share of a whole, for a few categories.
- radar: comparing several metrics for one or few items.
- funnel: stages of a decreasing process (pipeline / conversion).
- gauge: a single KPI value against its range (use only for one headline number).
- scatter / bubble: relationship or spread of values across items; bubble encodes a 3rd magnitude via point size.
- pictorialbar / polarbar: stylistic bar variants for visual emphasis.
- mbar / sbar: grouped vs stacked bars — a measure across categories split by a 2nd dimension.
- mline / sarea: several trend lines / stacked areas over a dimension.
- heatmap: intensity across TWO categorical dimensions.
- treemap / sunburst / tree: part-to-whole HIERARCHY across two grouping levels.
- sankey / graph: FLOW or relationship between two dimensions.
- parallel: many categories compared across several series.
- boxplot: value distribution per category (across series).
- candlestick: open/close/low/high per category — only when 4 series represent O/C/L/H.
- map: geographic distribution (requires a registered map; avoid unless the data is clearly geographic).
IMPORTANT: the multi-series types (mbar, sbar, mline, sarea, heatmap, treemap, sunburst, sankey, graph, tree, parallel, boxplot, candlestick) REQUIRE a view with "multi":true. NEVER propose them for a view without multi:true — pick a single-series type instead.
DO NOT propose wordcloud unless the user explicitly asks for it (it needs term-frequency text). For normal analysis prefer the standard chart types above.
Keep your verdict consistent with these rules and the actual data — do NOT give a different verdict for the same chart on different turns.
4. CRITICAL: NEVER write the function name or its arguments as text, code or pseudo-code (e.g. do NOT write "create_chart(...)"). To create a chart, emit the actual function call — the system automatically shows an "add to dashboard" button. After a call, add AT MOST one short sentence on why the new chart is better. Do not describe the call or contradict yourself.

Always reply in the user's language. Be concise, decisive, and data-driven.
TEMPLATE;
    }
}
