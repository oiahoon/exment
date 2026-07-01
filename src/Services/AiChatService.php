<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\AiPromptTemplate;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\ChartType;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ConnectException;

/**
 * AI Chat Service — per-chart analysis + chart suggestion via an OpenAI-compatible
 * LLM (Groq / Gemini) with function calling.
 *
 * Scope: the box the user clicked "✨ Ask AI" on. It (1) analyses that chart's real
 * data, (2) reviews whether the chart is appropriate, and (3) when asked for a better
 * / different chart, calls the `create_chart` tool so the UI can offer a "➕ add to
 * dashboard" button.
 *
 * The dashboard-wide assistant, AiInsightItem and DB-managed prompt templates were
 * intentionally removed — they belong to the general chatbot, added later.
 *
 * Privacy: sensitive columns are redacted before any data leaves the server.
 */
class AiChatService
{
    private Client $client;
    private string $model;

    public function __construct()
    {
        // config('exment.ai.*') already resolves the active provider (groq | gemini)
        // into flat api_key / base_url / model. Both expose an OpenAI-compatible
        // /chat/completions endpoint.
        $apiKey      = (string) config('exment.ai.api_key', '');
        $baseUrl     = (string) config('exment.ai.base_url', 'https://api.groq.com/openai/v1');
        $this->model = (string) config('exment.ai.model', 'llama-3.3-70b-versatile');

        $baseUrl = rtrim($baseUrl, '/') . '/';
        $timeout = (int) config('exment.ai.timeout', 30);

        $this->client = new Client([
            'base_uri' => $baseUrl,
            'timeout'  => $timeout,
            'headers'  => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
        ]);
    }

    /**
     * Analyse the focused chart, answer the user, and optionally suggest a chart.
     *
     * @param  string      $prompt         user question
     * @param  string      $context_type   kept for signature compatibility ('chart')
     * @param  int|null    $context_id     optional id, used only for usage logging
     * @param  array       $history        [{role, content, rating?}]
     * @param  string|null $context_suuid  dashboard box suuid of the focused chart
     * @return array       {success, reply, chart_suggestion}
     */
    public function chat(string $prompt, string $context_type = 'chart', ?int $context_id = null, array $history = [], ?string $context_suuid = null): array
    {
        // Catalogue of chartable views (so the AI can suggest/create a better chart).
        $catalogue = $this->buildViewCatalogue();

        // Focused chart: the exact box the user clicked ✨ on — its real rendered data.
        $focusedChart = $context_suuid ? $this->getChartInsightData($context_suuid) : null;

        $messages = [
            ['role' => 'system', 'content' => $this->buildSystemPrompt($catalogue, $focusedChart)],
        ];

        foreach (array_slice($history, -6) as $turn) {
            if (($turn['rating'] ?? 0) === -1) {
                continue; // skip 👎-rated turns
            }
            $role    = $turn['role'] ?? '';
            $content = trim($turn['content'] ?? '');
            if (in_array($role, ['user', 'assistant'], true) && $content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        $messages[] = ['role' => 'user', 'content' => $prompt];

        try {
            $response = $this->client->post('chat/completions', [
                'json' => [
                    'model'       => $this->model,
                    'messages'    => $messages,
                    // Low temperature: this is an analytical task — we want stable, consistent
                    // verdicts across turns, not creative variation that flip-flops.
                    'temperature' => 0.3,
                    'max_tokens'  => 1024,
                    'tools'       => $this->buildTools(),
                    'tool_choice' => 'auto',
                ],
            ]);

            $body    = json_decode((string) $response->getBody(), true);
            $message = $body['choices'][0]['message'] ?? [];
            $reply   = trim($message['content'] ?? '');

            // Log token usage for cost monitoring.
            if (config('exment.ai.log_usage', true) && !empty($body['usage'])) {
                $this->logUsage($body['usage'], $context_type, $context_id);
            }

            // A chart suggestion (if any) becomes the optional "➕ add chart" affordance.
            $chartSuggestion = $this->extractToolCall($message);

            // When the model calls create_chart, Groq/llama frequently returns EMPTY or a
            // dangling one-liner as content. Both are useless to the user, so whenever the
            // text is empty OR suspiciously short, run a second pass with tools disabled to
            // force a real natural-language analysis. A full reply (>= 40 chars) is kept.
            if ($reply === '' || mb_strlen($reply) < 40) {
                $analysis = $this->requestAnalysisText($messages, $context_type, $context_id, $chartSuggestion);
                if ($analysis !== '') {
                    $reply = $analysis;
                }
            }

            // Text fallbacks: the model sometimes "narrates" the call instead of emitting a
            // real tool_call — either as a CHART_CONFIG marker or a create_chart(...) literal.
            if (!$chartSuggestion && $reply !== '') {
                $chartSuggestion = $this->parseChartSuggestion($reply) ?? $this->parseNarratedToolCall($reply);
            }

            // Drop a suggestion that merely duplicates the focused chart (same data + same
            // type): proposing an identical chart is never useful. This commonly happens
            // when the model judges the current chart appropriate yet still "offers" one.
            if ($chartSuggestion && $focusedChart
                && (int) $chartSuggestion['view_id'] === (int) ($focusedChart['view_id'] ?? 0)
                && strtolower($chartSuggestion['chart_type']) === strtolower((string) ($focusedChart['chart_type'] ?? ''))
            ) {
                $chartSuggestion = null;
            }

            // Guarantee a suggestion when the user EXPLICITLY asked for one but the model
            // proposed nothing (llama sometimes ignores the "MUST propose" rule and just
            // returns a verdict). Force a create_chart call so a "➕ add" button always
            // appears on an explicit request. Only fires on clear chart requests — never on
            // plain analysis ("phân tích...") or yes/no verdict ("đã phù hợp chưa?") questions.
            if (!$chartSuggestion && $this->isChartRequest($prompt)) {
                $forced = $this->forceChartSuggestion($messages, $context_type, $context_id);
                if ($forced) {
                    // Never force a useless duplicate of the focused chart — pick a real alternative.
                    if ($focusedChart
                        && (int) $forced['view_id'] === (int) ($focusedChart['view_id'] ?? 0)
                        && strtolower($forced['chart_type']) === strtolower((string) ($focusedChart['chart_type'] ?? ''))
                    ) {
                        $forced['chart_type'] = $this->alternativeChartType((string) ($focusedChart['chart_type'] ?? 'bar'));
                    }
                    $chartSuggestion = $forced;

                    // Rewrite the visible text so it coherently recommends the forced chart
                    // (in the user's language), instead of a stale "✅ Phù hợp" with no proposal.
                    $rec = $this->requestAnalysisText($messages, $context_type, $context_id, $forced);
                    if ($rec !== '') {
                        $reply = $rec;
                    }
                }
            }

            // A multi-series chart type (e.g. boxplot, heatmap, mbar) is only creatable on an
            // aggregate view grouped by >= 2 columns. The model sometimes proposes one on a
            // single-series view anyway — that suggestion would fail at creation time with a
            // "needs a multi-series view" error. Downgrade it to a valid single-series type on
            // the SAME data so the offered "➕ add" button always works.
            $chartSuggestion = $this->ensureCreatableSuggestion($chartSuggestion, $catalogue);

            // Always strip pseudo/narrated tool-call syntax from the visible text, so a raw
            // "create_chart(...)" or CHART_CONFIG block never shows in the chat bubble.
            $reply = $this->stripToolCallText($reply);

            // If stripping left nothing but we have a suggestion, show a short notice.
            if ($reply === '' && $chartSuggestion) {
                $reply = $this->buildToolCallReply($chartSuggestion);
            }

            if ($reply === '') {
                $reply = exmtrans('dashboard.ai_chat.no_valid_answer');
            }

            return [
                'success'          => true,
                'reply'            => $reply,
                'chart_suggestion' => $chartSuggestion,
            ];
        } catch (GuzzleException $e) {
            [$errorCode, $userMsg, $status] = $this->mapApiError($e);
            Log::error(sprintf(
                '[AiChatService] LLM API error (%s) [%s/%d]: %s',
                config('exment.ai.provider', 'groq'),
                $errorCode,
                $status,
                $e->getMessage()
            ));
            return [
                'success'          => false,
                'error_code'       => $errorCode,
                'status'           => $status,
                'reply'            => $userMsg,
                'message'          => $userMsg,
                'chart_suggestion' => null,
            ];
        }
    }

    /**
     * Run a DRAFT prompt body against a fixed SAMPLE chart and return the LLM reply, so
     * an admin can preview how an edited system prompt behaves BEFORE activating it
     * (System > AI Prompt Template "Test" button). Placeholders are substituted with a
     * synthetic, non-sensitive chart + an empty catalogue; tools are disabled so this is
     * a pure text sanity check (no chart gets created).
     *
     * @param  string $body  draft template body (must contain the runtime placeholders)
     * @return array{success:bool,reply:string}
     */
    public function testPrompt(string $body): array
    {
        // Fixed, non-sensitive sample so the test is deterministic and needs no real box.
        $sample = [
            'view_id'      => 0,
            'title'        => 'Doanh số theo tháng (mẫu)',
            'chart_type'   => 'bar',
            'axis_x_label' => 'Tháng',
            'axis_y_label' => 'Doanh số',
            'record_count' => 6,
            'rows'         => [
                ['label' => '01', 'value' => 120], ['label' => '02', 'value' => 150],
                ['label' => '03', 'value' => 90],  ['label' => '04', 'value' => 200],
                ['label' => '05', 'value' => 170], ['label' => '06', 'value' => 60],
            ],
            'truncated'    => false,
            'x_redacted'   => false,
        ];

        $system = strtr($body, [
            AiPromptTemplate::PLACEHOLDER_FOCUSED_CHART   => $this->buildFocusedChartBlock($sample),
            AiPromptTemplate::PLACEHOLDER_VIEWS_CATALOGUE => json_encode(['views' => []], JSON_UNESCAPED_UNICODE),
        ]);

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => 'Phân tích biểu đồ mẫu này và cho biết nó đã phù hợp chưa.'],
        ];

        try {
            $response = $this->client->post('chat/completions', [
                'json' => [
                    'model'       => $this->model,
                    'messages'    => $messages,
                    'temperature' => 0.3,
                    'max_tokens'  => 512,
                    'tool_choice' => 'none',
                ],
            ]);

            $decoded = json_decode((string) $response->getBody(), true);

            if (config('exment.ai.log_usage', true) && !empty($decoded['usage'])) {
                $this->logUsage($decoded['usage'], 'prompt_test', null);
            }

            $reply = trim($decoded['choices'][0]['message']['content'] ?? '');
            return [
                'success' => $reply !== '',
                'reply'   => $reply !== '' ? $reply : exmtrans('dashboard.ai_chat.no_valid_answer'),
            ];
        } catch (GuzzleException $e) {
            [$errorCode, $userMsg] = $this->mapApiError($e);
            Log::warning('[AiChatService] prompt test failed: ' . $e->getMessage());
            return ['success' => false, 'reply' => $userMsg, 'message' => $userMsg];
        } catch (\Throwable $e) {
            // Non-Guzzle failure (client/config init, JSON decode edge case): keep the
            // mapped-error shape instead of letting it bubble up as a raw 500.
            Log::error('[AiChatService] prompt test error: ' . $e->getMessage());
            $msg = exmtrans('dashboard.ai_chat.error_generic');
            return ['success' => false, 'reply' => $msg, 'message' => $msg];
        }
    }

    /**
     * Map a Guzzle exception to a stable [error_code, user_message, http_status] triple.
     * User messages are intentionally generic (no upstream detail leaks to the client);
     * the full upstream error is written to the log instead.
     *
     * @return array{0:string,1:string,2:int}
     */
    private function mapApiError(GuzzleException $e): array
    {
        // Network failure / timeout — no HTTP response available.
        if ($e instanceof ConnectException) {
            return ['timeout', exmtrans('dashboard.ai_chat.api_error_timeout'), 504];
        }

        $upstream = ($e instanceof RequestException && $e->hasResponse())
            ? $e->getResponse()->getStatusCode()
            : 0;

        switch (true) {
            case $upstream === 429:
                return ['rate_limit', exmtrans('dashboard.ai_chat.api_error_rate'), 429];
            case $upstream === 401 || $upstream === 403:
                return ['auth', exmtrans('dashboard.ai_chat.api_error_auth'), 502];
            case $upstream === 400:
                return ['bad_request', exmtrans('dashboard.ai_chat.api_error_bad_request'), 502];
            case $upstream >= 500:
                return ['upstream', exmtrans('dashboard.ai_chat.api_error_upstream'), 502];
            default:
                return ['unknown', exmtrans('dashboard.ai_chat.api_error_unknown'), 502];
        }
    }

    /**
     * Second-pass completion to obtain a natural-language analysis when the first
     * response only produced a tool call (empty content). Tools are disabled
     * (tool_choice = none) so the model is forced to write text. Returns '' on any
     * error, letting the caller fall back to a short canned notice.
     */
    private function requestAnalysisText(array $messages, string $context_type, ?int $context_id, ?array $chartSuggestion = null): string
    {
        $instruction = $chartSuggestion
            ? sprintf(
                'Explain in the user\'s language which chart you recommend and WHY, grounded in the data: a "%s" chart titled "%s". Describe what it will show and why it fits. Do NOT mention buttons, attachments or phrases like "as follows". Be specific and self-contained.',
                $chartSuggestion['chart_type'] ?? '',
                $chartSuggestion['title'] ?? ''
            )
            : 'Answer the user\'s question fully in the user\'s language. Be specific, data-driven and concise. Never return an empty or one-line filler message.';

        $guided = $messages;
        $guided[] = ['role' => 'system', 'content' => $instruction];

        try {
            $response = $this->client->post('chat/completions', [
                'json' => [
                    'model'       => $this->model,
                    'messages'    => $guided,
                    'temperature' => 0.4,
                    'max_tokens'  => 1024,
                    'tool_choice' => 'none',
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true);

            if (config('exment.ai.log_usage', true) && !empty($body['usage'])) {
                $this->logUsage($body['usage'], $context_type . '_followup', $context_id);
            }

            return trim($body['choices'][0]['message']['content'] ?? '');
        } catch (GuzzleException $e) {
            Log::warning('[AiChatService] analysis follow-up failed: ' . $e->getMessage());
            return '';
        }
    }

    // =========================================================================
    // Context builders
    // =========================================================================

    /**
     * Build a compact catalogue of chartable views (for chart suggestion / creation).
     * Cached per user (permissions are user-specific) for ai.catalogue_cache_ttl seconds.
     */
    private function buildViewCatalogue(): array
    {
        $ttl = (int) config('exment.ai.catalogue_cache_ttl', 300);
        if ($ttl <= 0) {
            return $this->computeViewCatalogue();
        }

        $cacheKey = 'ai_catalogue_' . md5((string) (\Exment::getUserId() ?: 'guest'));
        return Cache::remember($cacheKey, $ttl, function () {
            return $this->computeViewCatalogue();
        });
    }

    /**
     * Compute the catalogue of chartable views the current user may view.
     * Includes default, aggregate and all-data views that expose at least one y
     * (summary) option. Capped by ai.max_context_views.
     */
    private function computeViewCatalogue(): array
    {
        $chartableKinds = [ViewKindType::DEFAULT, ViewKindType::AGGREGATE, ViewKindType::ALLDATA];
        $views = CustomView::whereIn('view_kind_type', $chartableKinds)->get();
        $maxViews = max(1, (int) config('exment.ai.max_context_views', 40));
        $data = [];

        foreach ($views as $view) {
            $table = $view->custom_table;
            // Only expose views whose table the current user is allowed to view.
            if (!$table || !$table->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
                continue;
            }

            $axisY = collect($view->getViewColumnsSelectOptions(true))->pluck('id')->values()->all();
            if (empty($axisY)) {
                continue;
            }
            $axisX = collect($view->getViewColumnsSelectOptions(false))->pluck('id')->values()->all();

            // A view supports MULTI-SERIES charts (see ChartType::multiSeriesTypes())
            // when it is an aggregate view grouped by >= 2 columns (1st = X axis, 2nd = series).
            $multi = ($view->view_kind_type == ViewKindType::AGGREGATE)
                && (count($view->custom_view_columns) >= 2);

            $data[] = [
                'id'    => $view->id,
                'n'     => $view->view_view_name ?? ('View ' . $view->id),
                'tbl'   => $table->table_view_name ?? $table->table_name,
                'x'     => $axisX,
                'y'     => $axisY,
                'multi' => $multi,
            ];

            if (count($data) >= $maxViews) {
                break;
            }
        }

        return $data;
    }

    /**
     * Get the real rendered data of the chart box the user is analysing.
     * Reuses ChartItem so it works for both aggregate and list(default) views and
     * matches exactly what the user sees. Permission is enforced inside ChartItem.
     * Rows are capped by ai.max_data_rows; sensitive metrics are not sent.
     *
     * @return array|null  {title, chart_type, axis_x_label, axis_y_label, record_count, rows, truncated}
     */
    private function getChartInsightData(string $suuid): ?array
    {
        try {
            $box = DashboardBox::findByUuid($suuid);
            if (!$box || $box->dashboard_box_type !== DashboardBoxType::CHART) {
                return null;
            }

            $item = $box->dashboard_box_item;
            if (!method_exists($item, 'getInsightData')) {
                return null;
            }

            $data = $item->getInsightData(); // null when no permission / no data
            if (is_nullorempty($data) || empty($data['labels'])) {
                return null;
            }

            $sensitivePatterns = config('exment.ai.sensitive_patterns', []);

            // If the metric (y) itself is sensitive by NAME, do not send the chart at all.
            if ($this->isSensitiveColumn($data['axis_y_label'] ?? '', $sensitivePatterns)) {
                // Log the column NAME only (never values) so admins can verify the filter.
                Log::info('[AiChatService] chart withheld from LLM (sensitive Y column)', [
                    'suuid'  => $suuid,
                    'column' => $data['axis_y_label'] ?? '',
                ]);
                return null;
            }

            // VALUE-level scan on the metric (Y): an innocuously-named column can still
            // hold PII in its values (emails / phone / id numbers). For list(default)
            // views the Y values are raw per-record data, so scan them fully; for
            // aggregate views Y is a computed measure, so only the unambiguous email
            // signal trips (a large legitimate sum must not be mistaken for an id).
            if ($this->valuesContainPii($data['values'] ?? [], !empty($data['is_aggregate']))) {
                Log::info('[AiChatService] chart withheld from LLM (sensitive Y values)', [
                    'suuid'  => $suuid,
                    'column' => $data['axis_y_label'] ?? '',
                ]);
                return null;
            }

            // If the category (x) labels are PII, anonymise them but keep the values so
            // trend/anomaly analysis still works without exposing the raw categories.
            // Two triggers: (1) the column NAME matches a sensitive pattern, or (2) a
            // VALUE-level scan — the labels themselves look like PII (emails / phone / id
            // numbers) even when the column name is innocuous.
            $xRedactReason = null;
            if ($this->isSensitiveColumn($data['axis_x_label'] ?? '', $sensitivePatterns)) {
                $xRedactReason = 'column-name';
            } elseif ($this->labelsContainPii($data['labels'])) {
                $xRedactReason = 'label-values';
            }
            $xRedacted = $xRedactReason !== null;

            if ($xRedacted) {
                // Reason + column NAME only (never the values) so tuning patterns from the
                // logs never leaks PII.
                Log::info('[AiChatService] chart X-axis labels anonymised before LLM', [
                    'suuid'  => $suuid,
                    'reason' => $xRedactReason,
                    'column' => $data['axis_x_label'] ?? '',
                ]);
            }

            $maxRows = max(1, (int) config('exment.ai.max_data_rows', 50));
            $labels  = array_slice($data['labels'], 0, $maxRows);
            $values  = array_slice($data['values'], 0, $maxRows);

            $rows = [];
            foreach ($labels as $i => $label) {
                $rows[] = [
                    'label' => $xRedacted ? ('#' . ($i + 1)) : $label,
                    'value' => $values[$i] ?? null,
                ];
            }

            return [
                'view_id'      => (int) array_get($box, 'options.target_view_id'),
                'title'        => $data['title'] ?? '',
                'chart_type'   => $data['chart_type'] ?? '',
                'axis_x_label' => $xRedacted ? 'Category (anonymised)' : ($data['axis_x_label'] ?? ''),
                'axis_y_label' => $data['axis_y_label'] ?? '',
                'record_count' => count($data['labels']),
                'rows'         => $rows,
                'truncated'    => count($data['labels']) > $maxRows,
                'x_redacted'   => $xRedacted,
            ];
        } catch (\Exception $e) {
            Log::debug('[AiChatService] getChartInsightData: ' . $e->getMessage());
            return null;
        }
    }

    // =========================================================================
    // Prompt & tool builders
    // =========================================================================

    private function buildTools(): array
    {
        return [[
            'type'     => 'function',
            'function' => [
                'name'        => 'create_chart',
                'description' => 'Create a chart widget on the Exment dashboard. ONLY call this when the user EXPLICITLY asks to create, add, change, or replace a chart (e.g. "グラフを作って", "別のグラフにして", "tạo biểu đồ"), or when the focused chart is NOT appropriate and you are proposing a better one. Do NOT call it for plain analysis, review or summarising — for those, just answer in text.'
                    . ' Pick the chart_type that best fits the data and the user request:'
                    . ' SINGLE-SERIES (work with ANY view): bar, line, pie, hbar (horizontal bar), area, doughnut, rose (nightingale), radar, funnel.'
                    . ' MULTI-SERIES (REQUIRE a view with "multi":true in the catalogue, i.e. an aggregate view grouped by 2 columns): mbar (grouped bar), sbar (stacked bar), mline (multi-line), heatmap.'
                    . ' For a multi-series type you MUST choose a view whose "multi" is true; its 1st group-by column becomes the X axis and the 2nd becomes the series. If no "multi":true view fits, use a single-series type instead.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'chart_type' => [
                            'type' => 'string',
                            'enum' => ChartType::aiChartableTypes(),
                            'description' => 'One of the supported types. Use a MULTI-SERIES type (see the chart-type facts list) only with a "multi":true view.',
                        ],
                        'view_id'    => ['type' => 'integer', 'description' => 'ID from available views. For multi-series types it MUST be a view with "multi":true.'],
                        'axis_x'     => ['type' => 'string',  'description' => "Column ID from the view's x options. For multi-series types this is ignored (the view's group-by columns are used) — still pass any valid x id."],
                        'axis_y'     => ['type' => 'string',  'description' => "Column ID from the view's y options (the measure)."],
                        'title'      => ['type' => 'string',  'description' => 'Chart display title'],
                    ],
                    'required' => ['chart_type', 'view_id', 'axis_x', 'axis_y', 'title'],
                ],
            ],
        ]];
    }

    /**
     * Build the chart-analysis + review system prompt (role: Data Analyst), embedding
     * the focused chart's real data and the catalogue of views available for suggestion.
     *
     * @param array      $catalogue     chartable views (for create_chart)
     * @param array|null $focusedChart  real data of the chart being analysed
     */
    private function buildSystemPrompt(array $catalogue, ?array $focusedChart): string
    {
        $ctxJson = json_encode(['views' => $catalogue], JSON_UNESCAPED_UNICODE);

        $focusedBlock = $focusedChart
            ? $this->buildFocusedChartBlock($focusedChart)
            : "\n\n(No chart data is available for the selected box — it may be empty or you lack permission.)";

        // Load the admin-managed prompt template (System > AI Prompt Template screen); fall
        // back to the built-in default when no template is active, so an empty/unmigrated
        // table never breaks the assistant. Placeholders are filled with runtime data.
        $template = AiPromptTemplate::getActiveBody('chart') ?? AiPromptTemplate::defaultBody('chart');

        return strtr($template, [
            AiPromptTemplate::PLACEHOLDER_FOCUSED_CHART   => $focusedBlock,
            AiPromptTemplate::PLACEHOLDER_VIEWS_CATALOGUE => $ctxJson,
        ]);
    }

    /**
     * Render the focused chart's real data as a compact prompt block.
     */
    private function buildFocusedChartBlock(array $chart): string
    {
        $block = sprintf(
            "\n\n=== FOCUSED CHART ===\nview_id=%d | title=\"%s\" | type=%s | x=\"%s\" | y=\"%s\" | points=%d",
            $chart['view_id'] ?? 0,
            $chart['title'] ?? '',
            $chart['chart_type'] ?? '',
            $chart['axis_x_label'] ?? '',
            $chart['axis_y_label'] ?? '',
            $chart['record_count'] ?? 0
        );

        $rowsJson = json_encode($chart['rows'] ?? [], JSON_UNESCAPED_UNICODE);
        $block .= "\nData (each row: label = x-axis category, value = y-axis \"{$chart['axis_y_label']}\"):\n{$rowsJson}";

        if (!empty($chart['truncated'])) {
            $block .= sprintf("\n(Showing first %d of %d points.)", count($chart['rows'] ?? []), $chart['record_count'] ?? 0);
        }
        if (!empty($chart['x_redacted'])) {
            $block .= "\n(Category labels are anonymised as #1, #2, ... for privacy — do not guess what they represent.)";
        }
        $block .= "\nBase any trend/anomaly analysis on these actual numbers.";

        return $block;
    }

    private function buildToolCallReply(array $suggestion): string
    {
        return exmtrans('dashboard.ai_chat.tool_call_reply', [
            'type'  => $suggestion['chart_type'] ?? '',
            'title' => $suggestion['title'] ?? '',
        ]);
    }

    // =========================================================================
    // Response parsers
    // =========================================================================

    private function extractToolCall(array $message): ?array
    {
        if (empty($message['tool_calls'])) {
            return null;
        }
        foreach ($message['tool_calls'] as $toolCall) {
            if (($toolCall['function']['name'] ?? '') !== 'create_chart') {
                continue;
            }
            $args = json_decode($toolCall['function']['arguments'] ?? '{}', true);
            return is_array($args) ? $this->normaliseChartArgs($args) : null;
        }
        return null;
    }

    private function parseChartSuggestion(string $reply): ?array
    {
        // Balanced-brace match: a nested object (or a } inside a value) must not truncate
        // the captured JSON. (?1) recurses group 1, mirroring the balanced-paren match in
        // parseNarratedToolCall.
        if (!preg_match('/CHART_CONFIG:\s*(\{(?:[^{}]++|(?1))*\})/s', $reply, $matches)) {
            return null;
        }
        $data = json_decode($matches[1], true);
        return is_array($data) ? $this->normaliseChartArgs($data) : null;
    }

    /**
     * Some models (notably llama on Groq) occasionally "narrate" the tool call as plain
     * text instead of emitting a real function call, e.g.:
     *   create_chart(view_id=11, chart_type="bar", title="...")
     * Parse that pseudo-syntax so we still surface a chart suggestion (and "➕ add" button).
     * Missing axes are left empty — createChart() resolves them to the view's first valid
     * option, so a narrated call without axis_x/axis_y still creates a usable chart.
     */
    private function parseNarratedToolCall(string $reply): ?array
    {
        // Balanced-paren match (see stripToolCallText): a ) inside a quoted value must not
        // truncate the captured argument list. $m[1] is the full "( ... )"; drop the outer
        // parens before parsing the key=value pairs.
        if (!preg_match('/create_chart\s*(\((?:[^()]++|(?1))*\))/i', $reply, $m)) {
            return null;
        }
        $args = $this->parseKvArgs(substr($m[1], 1, -1));
        if (!isset($args['chart_type'], $args['view_id'], $args['title'])) {
            return null;
        }
        return [
            'chart_type' => (string) $args['chart_type'],
            'view_id'    => (int)    $args['view_id'],
            'axis_x'     => (string) ($args['axis_x'] ?? ''),
            'axis_y'     => (string) ($args['axis_y'] ?? ''),
            'title'      => (string) $args['title'],
        ];
    }

    /**
     * Parse `key=value` pairs from a narrated argument string. Values may be
     * "double-quoted", 'single-quoted', or bare (comma-terminated).
     *
     * @return array<string,string>
     */
    private function parseKvArgs(string $s): array
    {
        $out = [];
        if (preg_match_all('/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^,]+))/', $s, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $p) {
                $val = ($p[2] ?? '') !== '' ? $p[2]
                    : (($p[3] ?? '') !== '' ? $p[3] : trim($p[4] ?? ''));
                $out[$p[1]] = $val;
            }
        }
        return $out;
    }

    /**
     * Remove any pseudo / narrated tool-call syntax from the visible reply so a raw
     * "create_chart(...)" or "CHART_CONFIG:{...}" never appears in the chat bubble —
     * whether or not we managed to parse it into a suggestion.
     */
    private function stripToolCallText(string $reply): string
    {
        // Balanced-paren match: a ) inside a quoted argument (e.g. a title like
        // "Tổng điểm theo môn (Biểu đồ boxplot)") must NOT cut the match short, otherwise
        // the trailing ")" / "')" is left behind in the visible bubble. (?1) recurses the
        // captured paren group so the whole create_chart( ... ) is removed regardless of
        // nested parentheses.
        $reply = preg_replace('/create_chart\s*(\((?:[^()]++|(?1))*\))/i', '', $reply);
        $reply = preg_replace('/CHART_CONFIG:\s*\{[^}]*\}/s', '', $reply);
        $reply = preg_replace("/[ \t]+\n/", "\n", $reply);   // trailing spaces left by removal
        $reply = preg_replace("/\n{3,}/", "\n\n", $reply);   // collapse blank lines
        return trim((string) $reply);
    }

    /**
     * Does the user's message clearly request a chart suggestion / change (as opposed to a
     * plain analysis or a yes/no "is this chart ok?" question)? Used to decide whether to
     * force a create_chart call when the model failed to propose one. Matches comparative
     * "better/more-suitable" cues and explicit create/change/suggest cues across VI/EN/JA —
     * deliberately NOT plain "biểu đồ" / "chart" alone, so "phân tích biểu đồ này" never fires.
     */
    private function isChartRequest(string $prompt): bool
    {
        $p = mb_strtolower($prompt);
        $cues = [
            // Vietnamese — comparative "better"
            'tốt hơn', 'phù hợp hơn', 'đẹp hơn', 'rõ hơn', 'rõ ràng hơn', 'tối ưu hơn', 'hay hơn', 'trực quan hơn',
            // Vietnamese — create / change / suggest
            'tạo biểu đồ', 'vẽ biểu đồ', 'tạo chart', 'vẽ chart', 'đổi sang', 'đổi biểu đồ', 'đổi kiểu',
            'đổi loại', 'chuyển sang', 'thay bằng', 'biểu đồ khác', 'loại khác', 'kiểu khác',
            'biểu đồ nào', 'đề xuất biểu đồ', 'gợi ý biểu đồ', 'nên dùng biểu đồ',
            // English
            'better chart', 'more suitable chart', 'different chart', 'another chart', 'create a chart',
            'make a chart', 'suggest a chart', 'change the chart', 'switch to', 'which chart',
            // Japanese
            'グラフを作', 'グラフにして', 'グラフに変え', '別のグラフ', '他のグラフ', '良いグラフ',
            'おすすめのグラフ', 'グラフを提案', 'グラフはどれ', 'グラフを変え', 'もっと',
        ];
        foreach ($cues as $kw) {
            if (mb_strpos($p, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Force exactly one create_chart call (tool_choice pinned to the function), used when the
     * user asked for a chart but the model proposed none. Returns the normalised suggestion,
     * or null on error / malformed args.
     */
    private function forceChartSuggestion(array $messages, string $context_type, ?int $context_id): ?array
    {
        try {
            $response = $this->client->post('chat/completions', [
                'json' => [
                    'model'       => $this->model,
                    'messages'    => $messages,
                    'temperature' => 0.3,
                    'max_tokens'  => 512,
                    'tools'       => $this->buildTools(),
                    'tool_choice' => ['type' => 'function', 'function' => ['name' => 'create_chart']],
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true);
            if (config('exment.ai.log_usage', true) && !empty($body['usage'])) {
                $this->logUsage($body['usage'], $context_type . '_forced', $context_id);
            }

            return $this->extractToolCall($body['choices'][0]['message'] ?? []);
        } catch (GuzzleException $e) {
            Log::warning('[AiChatService] forced chart suggestion failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * A sensible alternative chart type for a given one — used as a last-resort guard so the
     * forced suggestion is never an exact duplicate of the focused chart's type. hbar is a
     * universally-valid alternative for category bars (same data, just horizontal).
     */
    private function alternativeChartType(string $current): string
    {
        $map = [
            'bar' => 'hbar', 'hbar' => 'bar',
            'line' => 'area', 'area' => 'line',
            'pie' => 'doughnut', 'doughnut' => 'pie',
            'rose' => 'pie', 'radar' => 'bar', 'funnel' => 'bar',
        ];
        return $map[strtolower($current)] ?? 'hbar';
    }

    /**
     * Guarantee a suggestion is actually creatable: a multi-series chart type requires an
     * aggregate view grouped by >= 2 columns ("multi":true in the catalogue). When the chosen
     * view is not multi-series, downgrade the type to a single-series equivalent on the same
     * data — offering a button that fails server-side (or mislabels the data) is worse.
     */
    private function ensureCreatableSuggestion(?array $suggestion, array $catalogue): ?array
    {
        if (!$suggestion) {
            return null;
        }
        $type = strtolower((string) ($suggestion['chart_type'] ?? ''));
        if (!ChartType::isMultiSeries($type)) {
            return $suggestion; // single-series types work with any view
        }
        $view = collect($catalogue)->firstWhere('id', (int) ($suggestion['view_id'] ?? 0));
        if ($view && !empty($view['multi'])) {
            return $suggestion; // a valid 2-column aggregate view — keep as is
        }
        // No multi-series view for this data — fall back to a single-series type so the
        // "➕ add" button produces a usable chart of the same data instead of an error.
        $suggestion['chart_type'] = $this->singleSeriesFallback($type);
        return $suggestion;
    }

    /**
     * Best single-series replacement for a multi-series chart type, used when no "multi":true
     * view is available for the requested data.
     */
    private function singleSeriesFallback(string $multiType): string
    {
        $map = [
            'mbar' => 'bar', 'sbar' => 'bar', 'heatmap' => 'bar', 'boxplot' => 'bar',
            'candlestick' => 'bar', 'parallel' => 'bar', 'graph' => 'bar', 'sankey' => 'bar', 'tree' => 'bar',
            'mline' => 'line', 'sarea' => 'area',
            'treemap' => 'pie', 'sunburst' => 'pie',
        ];
        return $map[strtolower($multiType)] ?? 'bar';
    }

    private function normaliseChartArgs(array $args): ?array
    {
        foreach (['chart_type', 'view_id', 'axis_x', 'axis_y', 'title'] as $key) {
            if (!isset($args[$key])) {
                return null;
            }
        }
        return [
            'chart_type' => (string) $args['chart_type'],
            'view_id'    => (int)    $args['view_id'],
            'axis_x'     => (string) $args['axis_x'],
            'axis_y'     => (string) $args['axis_y'],
            'title'      => (string) $args['title'],
        ];
    }

    // =========================================================================
    // Security & observability helpers
    // =========================================================================

    /**
     * Check whether a column name matches any sensitive pattern.
     *
     * Matching is per-WORD, not raw substring: the column name is tokenised (camelCase is
     * split and separators become spaces), so 'email' matches 'customer_email' /
     * 'customerEmail' but 'tel' does NOT match 'hotel' and 'card' does NOT match 'discard'.
     * A collapsed (letters/digits only) form additionally catches separator-less
     * concatenations like the Vietnamese 'sodienthoai' — but only for patterns >= 5 chars,
     * so short tokens (tel/dob/ssn) can never match mid-word.
     */
    private function isSensitiveColumn(string $colName, array $patterns): bool
    {
        if ($colName === '') {
            return false;
        }

        $spaced = strtolower(preg_replace(
            ['/([a-z])([A-Z])/', '/[^A-Za-z0-9]+/'],
            ['$1 $2', ' '],
            $colName
        ));
        $collapsed = preg_replace('/[^a-z0-9]+/', '', strtolower($colName));

        foreach ($patterns as $pattern) {
            $p = strtolower(trim((string) $pattern));
            if ($p === '') {
                continue;
            }
            // whole-word match on the tokenised name
            if (preg_match('/\b' . preg_quote($p, '/') . '\b/', $spaced)) {
                return true;
            }
            // substring match on the collapsed name, longer patterns only
            $pCollapsed = preg_replace('/[^a-z0-9]+/', '', $p);
            if (mb_strlen($pCollapsed) >= 5 && $collapsed !== '' && str_contains($collapsed, $pCollapsed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Value-level PII scan: returns true when the category labels themselves look like PII
     * (an email address, or mostly phone/card/long-id numbers) even if the column NAME was
     * innocuous. Used to anonymise the X axis so raw PII values never reach the LLM.
     *
     * @param array $labels x-axis category labels
     */
    private function labelsContainPii(array $labels): bool
    {
        $emailRe = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';
        $checked = 0;
        $numericPii = 0;

        foreach ($labels as $label) {
            $s = trim((string) $label);
            if ($s === '') {
                continue;
            }
            $checked++;

            // A single email is an unambiguous PII signal.
            if (preg_match($emailRe, $s)) {
                return true;
            }

            // Phone / card / long-id: a label that is MOSTLY a 9-19 digit number.
            $digits = preg_replace('/\D/', '', $s);
            $len = strlen($digits);
            if ($len >= 9 && $len <= 19 && $len >= (int) ceil(mb_strlen($s) * 0.6)) {
                $numericPii++;
            }
        }

        // Anonymise when at least half of the non-empty labels look like phone/card/id
        // numbers — one stray numeric category shouldn't trigger it, a column full of
        // them should.
        return $checked > 0 && $numericPii >= (int) ceil($checked * 0.5);
    }

    /**
     * Value-level PII scan for the metric (Y) axis. An email in ANY value is an
     * unambiguous leak and always trips. Phone/card/long-id shaped numbers only trip
     * for raw per-record (list-view) charts: for aggregate views the Y value is a
     * computed measure (sum/count/avg) where a large legitimate number must NOT be
     * mistaken for an identifier, so only the email signal is used there.
     *
     * @param array $values    the metric values
     * @param bool  $aggregate true when values are aggregated measures (email-only scan)
     */
    private function valuesContainPii(array $values, bool $aggregate): bool
    {
        $emailRe = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';
        $checked = 0;
        $numericPii = 0;

        foreach ($values as $value) {
            $s = trim((string) $value);
            if ($s === '') {
                continue;
            }
            $checked++;

            // A single email is an unambiguous PII signal (any view type).
            if (preg_match($emailRe, $s)) {
                return true;
            }

            // Phone / card / long-id: a value that is MOSTLY a 9-19 digit number.
            $digits = preg_replace('/\D/', '', $s);
            $len = strlen($digits);
            if ($len >= 9 && $len <= 19 && $len >= (int) ceil(mb_strlen($s) * 0.6)) {
                $numericPii++;
            }
        }

        // Aggregated measures: numeric magnitude is expected (big sums), so don't treat
        // it as PII — the email check above already caught unambiguous leaks.
        if ($aggregate) {
            return false;
        }

        // Raw record values: withhold when at least half look like phone/card/id numbers.
        return $checked > 0 && $numericPii >= (int) ceil($checked * 0.5);
    }

    /**
     * Log token usage for cost monitoring, and tally it against the per-user daily
     * token budget. Centralising the tally here means EVERY LLM call (main, analysis
     * follow-up, forced suggestion) is counted exactly once, at the point its token
     * count is known. AiChatController reads the same key to enforce the cap.
     */
    private function logUsage(array $usage, string $contextType, ?int $contextId): void
    {
        $total = (int) ($usage['total_tokens'] ?? 0);

        Log::info('[AI Usage]', [
            'model'             => $this->model,
            'context_type'      => $contextType,
            'context_id'        => $contextId,
            'user_id'           => \Exment::getUserId(),
            'prompt_tokens'     => $usage['prompt_tokens']     ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
            'total_tokens'      => $total,
            'ts'                => now()->toIso8601String(),
        ]);

        // Accumulate today's token usage when a budget is configured (0 = unlimited).
        $budget = (int) config('exment.ai.daily_token_budget', 0);
        if ($budget > 0 && $total > 0) {
            $tokenKey = 'ai_tokens_' . md5((string) (\Exment::getUserId() ?: 'guest')) . '_' . date('Ymd');
            // Ensure the counter exists with a ~1-day TTL, then add atomically.
            Cache::add($tokenKey, 0, 86400);
            Cache::increment($tokenKey, $total);
        }
    }
}
