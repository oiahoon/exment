<?php

namespace Exceedone\Exment\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\DashboardBox;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Services\AiChatService;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\ChartType;
use Exceedone\Exment\Enums\ChartOptionType;
use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Enums\Permission;

/**
 * AI Chat Controller — per-chart analysis + chart creation.
 *
 * POST /admin/webapi/ai-chat          - analyse the focused chart, answer, optionally suggest a chart
 * POST /admin/webapi/ai-chart-create  - create a DashboardBox from an AI chart suggestion
 *
 * Security: routes sit under [adminweb, admin] middleware, so the user is always
 * authenticated. createChart additionally verifies dashboard edit permission and
 * the underlying table's view permission.
 *
 * NOTE: the dashboard-wide assistant was intentionally removed — it belongs to the
 * general chatbot, added later. These endpoints are scoped to a single chart.
 */
class AiChatController extends AdminControllerBase
{
    /**
     * Handle a chart-analysis chat request.
     *
     * Request body (JSON):
     *   prompt         string   required
     *   context_suuid  string   dashboard box suuid of the focused chart (optional)
     *   history        array    [{role, content, rating}]  (optional)
     *
     * Response 200: {success, reply, chart_suggestion}
     * Response 422: {success:false, message}
     * Response 429: {success:false, message}
     */
    public function chat(Request $request): JsonResponse
    {
        // --- Validate input first (invalid requests must not consume quota) ---
        $prompt = trim((string) $request->input('prompt', ''));
        if ($prompt === '') {
            return response()->json(['success' => false, 'message' => 'Prompt is required.'], 422);
        }

        $history = $request->input('history', []);
        if (!is_array($history)) {
            $history = [];
        }

        $contextSuuid = $request->input('context_suuid');
        $contextSuuid = is_string($contextSuuid) && $contextSuuid !== '' ? $contextSuuid : null;

        $userId = (string) (\Exment::getUserId() ?: $request->ip());

        // --- Cache: an identical (user + chart + prompt + history) request within TTL is
        // served from cache with NO LLM call, so repeats (re-asks, double-clicks, demo
        // retries) don't burn the provider quota — and a cache hit also skips the rate
        // limit below. Keyed per user because chart data/permissions are user-specific. ---
        $cacheTtl = (int) config('exment.ai.chat_cache_ttl', 300);
        $cacheKey = null;
        if ($cacheTtl > 0) {
            $cacheKey = 'ai_chat_' . md5((string) json_encode([
                'u' => $userId,
                's' => $contextSuuid,
                'p' => $prompt,
                'h' => $history,
            ]));
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return response()->json($cached, 200);
            }
        }

        // --- Rate limiting: max N requests per user within a ROLLING 1-hour window.
        // Anchoring the window at the user's first request avoids the calendar-hour
        // boundary doubling of a fixed date('YmdH') bucket (e.g. 10:59 + 11:00 = 2×limit).
        // Cache hits above skip this entirely. ---
        $limit   = (int) config('exment.ai.rate_limit', 30);
        $rateKey = 'ai_rate_' . md5($userId);
        $rate    = Cache::get($rateKey);
        $now     = time();
        if (!is_array($rate) || ($now - (int) ($rate['start'] ?? 0)) >= 3600) {
            $rate = ['start' => $now, 'count' => 0];
        }
        if ($rate['count'] >= $limit) {
            return response()->json([
                'success' => false,
                'message' => exmtrans('dashboard.ai_chat.error_rate_limit', ['limit' => $limit]),
            ], 429);
        }
        $rate['count']++;
        // TTL = remaining window life, so the bucket expires exactly 1h after the first hit.
        Cache::put($rateKey, $rate, max(1, 3600 - ($now - (int) $rate['start'])));

        // --- Daily token budget: block once the user's accumulated token usage for today
        // reaches the cap (config exment.ai.daily_token_budget; 0 = unlimited). Tokens are
        // tallied in AiChatService after each real LLM call, so a cache hit never spends
        // budget. The same per-user/day key is used on both sides. ---
        $tokenBudget = (int) config('exment.ai.daily_token_budget', 0);
        if ($tokenBudget > 0) {
            $tokenKey = 'ai_tokens_' . md5((string) (\Exment::getUserId() ?: 'guest')) . '_' . date('Ymd');
            if ((int) Cache::get($tokenKey, 0) >= $tokenBudget) {
                return response()->json([
                    'success' => false,
                    'message' => exmtrans('dashboard.ai_chat.error_token_budget'),
                ], 429);
            }
        }

        $service = app(AiChatService::class);
        $result  = $service->chat($prompt, 'chart', null, $history, $contextSuuid);

        // On failure, surface the upstream-mapped status (429/502/504...) so the client
        // can react correctly, instead of collapsing every error into a generic 500.
        $status = $result['success'] ? 200 : (int) ($result['status'] ?? 500);
        unset($result['status']); // internal-only field, not part of the API contract

        // Cache successful answers only — a transient error (429/timeout) must stay retryable.
        if ($cacheKey && ($result['success'] ?? false)) {
            Cache::put($cacheKey, $result, $cacheTtl);
        }

        return response()->json($result, $status);
    }

    /**
     * Create a chart DashboardBox from an AI suggestion.
     *
     * Request body (JSON):
     *   dashboard_id  int     required
     *   chart_config  object  {chart_type, view_id, axis_x, axis_y, title}  required
     *
     * Response 201: {success:true,  message, box_suuid}
     * Response 422: {success:false, message}
     * Response 403: {success:false, message}
     */
    public function createChart(Request $request): JsonResponse
    {
        $dashboardId = (int) $request->input('dashboard_id', 0);
        $chartConfig = $request->input('chart_config', []);

        if (!is_array($chartConfig) || empty($chartConfig)) {
            return response()->json(['success' => false, 'message' => 'chart_config is required.'], 422);
        }

        // --- Validate & authorise dashboard ---
        $dashboard = Dashboard::find($dashboardId);
        if (!$dashboard) {
            return response()->json(['success' => false, 'message' => 'Dashboard not found.'], 422);
        }
        if (!$dashboard->hasEditPermission()) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to edit this dashboard.'], 403);
        }

        // --- Validate view ---
        $viewId = (int) ($chartConfig['view_id'] ?? 0);
        $view   = CustomView::find($viewId);
        if (!$view) {
            return response()->json(['success' => false, 'message' => 'View not found.'], 422);
        }
        $tableId = $view->custom_table_id;

        // --- Authorise the underlying table (avoid charting tables the user cannot view) ---
        $table = $view->custom_table;
        if (!$table || !$table->hasPermission(Permission::AVAILABLE_VIEW_CUSTOM_VALUE)) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to view this table.'], 403);
        }

        // --- Validate chart_type (Chart.js + all ECharts types) ---
        // Normalise to lowercase first: our tokens are lowercase (e.g. 'effectscatter'),
        // but the LLM often returns ECharts' native camelCase spelling ('effectScatter',
        // 'pictorialBar', 'themeRiver'...). The renderer's switch also expects lowercase,
        // so lowercasing here makes validation, storage and rendering all consistent.
        $rawChartType = trim((string) ($chartConfig['chart_type'] ?? ''));
        $chartType = strtolower($rawChartType);
        if (!in_array($chartType, ChartType::aiChartableTypes(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid chart_type: ' . $rawChartType,
            ], 422);
        }

        // --- Multi-series types require an aggregate view grouped by >= 2 columns ---
        if (ChartType::isMultiSeries($chartType)) {
            $isAggregate2 = ($view->view_kind_type == ViewKindType::AGGREGATE)
                && (count($view->custom_view_columns) >= 2);
            if (!$isAggregate2) {
                return response()->json([
                    'success' => false,
                    'message' => 'This chart type needs a multi-series view: an aggregate view grouped by at least 2 columns.',
                ], 422);
            }
        }

        // --- Resolve axis values against the view's real options ---
        // The LLM occasionally returns an axis id that isn't valid for the chosen view
        // (or a label instead of an id). Rather than failing the whole request, fall back
        // to the view's first valid option so chart creation stays robust.
        $xOptions = collect($view->getViewColumnsSelectOptions(false))->pluck('id')->map(fn ($v) => (string) $v);
        $yOptions = collect($view->getViewColumnsSelectOptions(true))->pluck('id')->map(fn ($v) => (string) $v);

        if ($xOptions->isEmpty() || $yOptions->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'The selected view has no chartable columns.'], 422);
        }

        $axisX = (string) ($chartConfig['axis_x'] ?? '');
        $axisY = (string) ($chartConfig['axis_y'] ?? '');
        if (!$xOptions->contains($axisX)) {
            $axisX = (string) $xOptions->first();
        }
        if (!$yOptions->contains($axisY)) {
            $axisY = (string) $yOptions->first();
        }

        // --- Find a free, renderable (row, column) slot within the dashboard layout ---
        $slot = $this->findFreeSlot($dashboard);
        if ($slot === null) {
            return response()->json([
                'success' => false,
                'message' => exmtrans('dashboard.ai_chat.dashboard_full'),
            ], 422);
        }

        // --- Create DashboardBox ---
        $box = new DashboardBox();
        $box->dashboard_id            = $dashboardId;
        $box->dashboard_box_type      = DashboardBoxType::CHART;
        // Truncate to the column limit (varchar 40). The LLM often returns a longer,
        // verbose title, which would throw a "Data too long" QueryException on save.
        $boxTitle = trim((string) ($chartConfig['title'] ?? ''));
        $box->dashboard_box_view_name = mb_substr($boxTitle !== '' ? $boxTitle : 'AI Chart', 0, 40);
        $box->row_no                  = $slot['row_no'];
        $box->column_no               = $slot['column_no'];
        // Default display option: show a legend for circular/multi-series charts (so
        // slices/series are identifiable); begin-at-zero for plain axis charts.
        $defaultChartOptions = (ChartType::isCircular($chartType) || ChartType::isMultiSeries($chartType))
            ? [(string) ChartOptionType::LEGEND]
            : [(string) ChartOptionType::BEGIN_ZERO];

        $box->options = [
            'target_table_id'  => $tableId,
            'target_view_id'   => $viewId,
            'chart_type'       => $chartType,
            'chart_axisx'      => $axisX,
            'chart_axisy'      => $axisY,
            'chart_axis_label' => [],
            'chart_axis_name'  => [],
            'chart_options'    => $defaultChartOptions,
        ];
        $box->save();

        return response()->json([
            'success'   => true,
            'message'   => 'Chart created successfully.',
            'box_suuid' => $box->suuid,
        ], 201);
    }

    /**
     * Find the first free, renderable (row_no, column_no) slot in the dashboard layout.
     * Only rows/columns that the dashboard actually renders are considered, so the new
     * box is guaranteed to be visible. Returns null when the dashboard is full.
     *
     * @param  Dashboard $dashboard
     * @return array|null  ['row_no' => int, 'column_no' => int]
     */
    private function findFreeSlot(Dashboard $dashboard): ?array
    {
        $maxRows = (int) config('exment.dashboard_rows', 4);

        for ($row = 1; $row <= $maxRows; $row++) {
            $columns = (int) $dashboard->getOption('row' . $row);
            if ($columns <= 0) {
                continue; // row not displayed
            }

            $taken = DashboardBox::where('dashboard_id', $dashboard->id)
                ->where('row_no', $row)
                ->pluck('column_no')
                ->all();

            for ($col = 1; $col <= $columns; $col++) {
                if (!in_array($col, $taken, false)) {
                    return ['row_no' => $row, 'column_no' => $col];
                }
            }
        }

        return null;
    }
}
