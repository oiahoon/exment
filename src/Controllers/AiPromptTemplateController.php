<?php

namespace Exceedone\Exment\Controllers;

use Encore\Admin\Form;
use Encore\Admin\Grid;
use Encore\Admin\Layout\Content;
use Encore\Admin\Facades\Admin;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Facades\Cache;
use Exceedone\Exment\Model\AiPromptTemplate;
use Exceedone\Exment\Services\AiChatService;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Auth\Permission as Checker;

/**
 * AI Prompt Template management (system setting).
 *
 * Lets a system admin edit the AI's system prompt from the UI instead of code.
 * Only the active template for a context_type is used at runtime (see
 * AiChatService::buildSystemPrompt). Access is restricted to users with the
 * SYSTEM permission.
 */
class AiPromptTemplateController extends AdminControllerBase
{
    use HasResourceActions;

    public function __construct()
    {
        $this->setPageInfo(
            exmtrans("ai_prompt_template.header"),
            exmtrans("ai_prompt_template.header"),
            exmtrans("ai_prompt_template.description"),
            'fa-magic'
        );
    }

    /**
     * Restrict the whole screen to system administrators.
     */
    protected function guardSystemPermission(): void
    {
        if (!\Exment::user() || !\Exment::user()->hasPermission(Permission::SYSTEM)) {
            Checker::error();
        }
    }

    /**
     * Index interface.
     */
    public function index(Request $request, Content $content)
    {
        $this->guardSystemPermission();
        return $this->AdminContent($content)->body($this->grid());
    }

    /**
     * Make a grid builder.
     *
     * @return Grid
     */
    protected function grid()
    {
        $this->guardSystemPermission();

        $grid = new Grid(new AiPromptTemplate());

        $grid->column('id', 'ID')->sortable();
        $grid->column('context_type', exmtrans('ai_prompt_template.context_type'))
            ->display(function ($v) {
                return array_get(AiPromptTemplate::contextTypeOptions(), $v, $v);
            });
        $grid->column('template_name', exmtrans('ai_prompt_template.template_name'));
        $grid->column('active', exmtrans('ai_prompt_template.active'))->display(function ($v) {
            return $v
                ? '<span class="label label-success">ON</span>'
                : '<span class="label label-default">OFF</span>';
        })->escape(false);
        $grid->column('updated_at', exmtrans('common.updated_at'))->sortable();

        $grid->model()->orderBy('context_type')->orderByDesc('active')->orderByDesc('updated_at');

        $grid->filter(function ($filter) {
            $filter->equal('context_type', exmtrans('ai_prompt_template.context_type'))
                ->select(AiPromptTemplate::contextTypeOptions());
            $filter->like('template_name', exmtrans('ai_prompt_template.template_name'));
        });

        return $grid;
    }

    /**
     * Make a form builder.
     *
     * @param mixed $id
     * @return Form|false
     */
    protected function form($id = null)
    {
        $this->guardSystemPermission();

        $template = AiPromptTemplate::find($id);
        if (isset($id) && !isset($template)) {
            Checker::notFoundOrDeny();
            return false;
        }

        $form = new Form(new AiPromptTemplate());

        $form->select('context_type', exmtrans('ai_prompt_template.context_type'))
            ->options(AiPromptTemplate::contextTypeOptions())
            ->default('chart')
            ->required()
            ->help(exmtrans('ai_prompt_template.help.context_type'));

        $form->text('template_name', exmtrans('ai_prompt_template.template_name'))
            ->required()
            ->rules('max:255');

        $form->textarea('description', exmtrans('ai_prompt_template.description_field'))
            ->rows(2);

        // (B) "Restore default" button — refills the body with the built-in default,
        // so a broken/edited prompt can be reset in one click.
        $form->html(
            '<button type="button" id="ai-prompt-restore-default" class="btn btn-sm btn-default">'
            . '<i class="fa fa-undo"></i>&nbsp;' . esc_html(exmtrans('ai_prompt_template.restore_default')) . '</button>',
            ' '
        );
        $this->addRestoreDefaultScript();

        $form->textarea('body', exmtrans('ai_prompt_template.body'))
            ->rows(20)
            ->required()
            ->rules('max:20000')
            ->default(AiPromptTemplate::defaultBody('chart'))
            ->help(exmtrans('ai_prompt_template.help.body'));

        // (L4) "Test" — run the draft prompt against a fixed sample chart via the LLM and
        // show the reply, so a behaviourally-bad prompt is caught BEFORE it is activated.
        // Validation only catches missing placeholders; this catches bad wording/behaviour.
        $form->html(
            '<button type="button" id="ai-prompt-test-run" class="btn btn-sm btn-info">'
            . '<i class="fa fa-play-circle"></i>&nbsp;' . esc_html(exmtrans('ai_prompt_template.test')) . '</button>'
            . '<div id="ai-prompt-test-result" class="ai-prompt-test-result" style="display:none;"></div>',
            ' '
        );
        $this->addTestScript();

        // Use switchbool (Exment's toggle), NOT the raw switch() field: the bundled
        // SwitchField submits 'on'/'off' yet its HasOptionRule only accepts 1/0, so a
        // plain switch always fails validation in this build. switchbool submits 1/0 and
        // round-trips with the boolean cast (it is the toggle used across Exment).
        $form->switchbool('active', exmtrans('ai_prompt_template.active'))
            ->default(1)
            ->help(exmtrans('ai_prompt_template.help.active'));

        $form->tools(function (Form\Tools $tools) {
            $tools->disableView();
        });

        // (A) Block saving a prompt that dropped a required placeholder — those tokens are
        // replaced with real chart data at runtime, so losing them silently degrades the AI.
        $form->saving(function () {
            $body = (string) request()->input('body', '');
            $missing = [];
            foreach ([
                AiPromptTemplate::PLACEHOLDER_FOCUSED_CHART,
                AiPromptTemplate::PLACEHOLDER_VIEWS_CATALOGUE,
            ] as $placeholder) {
                if (mb_strpos($body, $placeholder) === false) {
                    $missing[] = $placeholder;
                }
            }

            if (!empty($missing)) {
                $error = new MessageBag([
                    'title'   => exmtrans('ai_prompt_template.error.missing_placeholder_title'),
                    'message' => exmtrans('ai_prompt_template.error.missing_placeholder', ['placeholders' => implode(', ', $missing)]),
                ]);
                return back()->withInput()->with(compact('error'));
            }
        });

        // (L3) Enforce a SINGLE active template per context_type: activating this one
        // deactivates the others, so AiChatService::getActiveBody() is never ambiguous
        // (previously "most recently updated active wins" silently picked one of several).
        $form->saved(function (Form $form) {
            $model = $form->model();
            if ($model && $model->active) {
                AiPromptTemplate::where('context_type', $model->context_type)
                    ->where('id', '<>', $model->id)
                    ->where('active', true)
                    ->update(['active' => false]);
            }
        });

        return $form;
    }

    /**
     * Per-admin rolling-hour rate limit for the "Test" preview (a billable LLM call).
     * Returns a 429 JsonResponse when the limit is hit, or null when the request may
     * proceed. Uses the same window algorithm as AiChatController with its own key.
     *
     * @return JsonResponse|null
     */
    protected function throttleTest(): ?JsonResponse
    {
        $limit   = max(1, (int) config('exment.ai.rate_limit', 30));
        $rateKey = 'ai_prompt_test_rate_' . md5((string) (\Exment::getUserId() ?: request()->ip()));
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

        // Daily token budget: the same per-user/day cap the chat endpoint enforces.
        // testPrompt() tallies its usage into this key via AiChatService::logUsage, so
        // previews count toward (and are blocked by) the daily cap. 0 = unlimited.
        // Key must match AiChatService/AiChatController exactly ('guest' fallback).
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

        return null;
    }

    /**
     * Test endpoint — run a draft prompt body against a fixed sample chart and return
     * the LLM reply, without saving anything. Lets a system admin preview an edited
     * prompt's behaviour before activating it.
     *
     * Request (POST): body string (the draft template body)
     * Response 200: {success:true, reply}
     * Response 422: {success:false, message}  (empty body / missing placeholder)
     * Response 502: {success:false, message}  (LLM error)
     */
    public function test(Request $request): JsonResponse
    {
        $this->guardSystemPermission();

        $body = trim((string) $request->input('body', ''));
        if ($body === '') {
            return response()->json([
                'success' => false,
                'message' => exmtrans('ai_prompt_template.error.empty_body'),
            ], 422);
        }

        // Same guard as saving(): a prompt missing the runtime placeholders is invalid —
        // block the test too, so the admin fixes it before spending an LLM call.
        $missing = [];
        foreach ([
            AiPromptTemplate::PLACEHOLDER_FOCUSED_CHART,
            AiPromptTemplate::PLACEHOLDER_VIEWS_CATALOGUE,
        ] as $placeholder) {
            if (mb_strpos($body, $placeholder) === false) {
                $missing[] = $placeholder;
            }
        }
        if (!empty($missing)) {
            return response()->json([
                'success' => false,
                'message' => exmtrans('ai_prompt_template.error.missing_placeholder', ['placeholders' => implode(', ', $missing)]),
            ], 422);
        }

        // Throttle: each preview is a real (billable) LLM call. Cap per-admin to a rolling
        // hour so a stuck "Test" button or an over-eager editor can't burn the provider
        // quota. Mirrors AiChatController's rolling-window limiter, with its own cache key
        // (counted only after validation passes, so invalid drafts never consume the quota).
        if (($rateError = $this->throttleTest()) !== null) {
            return $rateError;
        }

        $result = app(AiChatService::class)->testPrompt($body);
        return response()->json($result, ($result['success'] ?? false) ? 200 : 502);
    }

    /**
     * Inject the JS that powers the "Restore default" button: replace the body
     * textarea with the built-in default template (after a confirm).
     */
    protected function addRestoreDefaultScript(): void
    {
        $default = json_encode(AiPromptTemplate::defaultBody('chart'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $confirm = json_encode(exmtrans('ai_prompt_template.restore_confirm'), JSON_UNESCAPED_UNICODE);

        $script = <<<JS
        $(function () {
            var defaultBody = {$default};
            $('#ai-prompt-restore-default').off('click').on('click', function () {
                if (window.confirm({$confirm})) {
                    $('textarea[name=body]').val(defaultBody);
                }
            });
        });
JS;
        Admin::script($script);
    }

    /**
     * Inject the JS powering the "Test" button: POST the current body textarea to the
     * test endpoint and render the LLM's reply inline (no save).
     */
    protected function addTestScript(): void
    {
        $url = admin_url('webapi/ai-prompt-test');
        $lang = json_encode([
            'testing'      => exmtrans('ai_prompt_template.testing'),
            'result_title' => exmtrans('ai_prompt_template.test_result_title'),
            'empty'        => exmtrans('ai_prompt_template.error.empty_body'),
            'failed'       => exmtrans('ai_prompt_template.test_failed'),
        ], JSON_UNESCAPED_UNICODE);

        $script = <<<JS
        $(function () {
            var L = {$lang};
            var url = '{$url}';
            var \$btn = $('#ai-prompt-test-run');
            var \$box = $('#ai-prompt-test-result');

            \$btn.off('click').on('click', function () {
                var body = $('textarea[name=body]').val() || '';
                if (!body.trim()) { \$box.show().html('<div class="text-red">' + L.empty + '</div>'); return; }

                \$btn.prop('disabled', true);
                \$box.show().html('<i class="fa fa-spinner fa-spin"></i> ' + L.testing);

                $.ajax({
                    url: url,
                    type: 'POST',
                    data: { body: body, _token: LA.token },
                    success: function (res) {
                        if (res && res.success) {
                            \$box.html('<div class="ai-prompt-test-title">' + L.result_title + '</div><div class="ai-prompt-test-reply"></div>');
                            \$box.find('.ai-prompt-test-reply').text(res.reply || '');
                        } else {
                            \$box.html('<div class="text-red">' + ((res && res.message) ? res.message : L.failed) + '</div>');
                        }
                    },
                    error: function (xhr) {
                        var msg = (xhr && xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : L.failed;
                        \$box.html('<div class="text-red">' + msg + '</div>');
                    },
                    complete: function () { \$btn.prop('disabled', false); }
                });
            });

            var styleId = 'ai-prompt-test-style';
            if (!document.getElementById(styleId)) {
                var s = document.createElement('style');
                s.id = styleId;
                s.innerHTML = '.ai-prompt-test-result{margin-top:10px;padding:12px;border:1px solid #d2d6de;border-radius:6px;background:#f9fafb;}'
                    + '.ai-prompt-test-title{font-weight:600;margin-bottom:6px;color:#7c4dff;}'
                    + '.ai-prompt-test-reply{white-space:pre-wrap;line-height:1.55;}';
                document.head.appendChild(s);
            }
        });
JS;
        Admin::script($script);
    }
}
