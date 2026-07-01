<?php

namespace Exceedone\Exment\DashboardBoxItems;

use Encore\Admin\Facades\Admin;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomViewSummary;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\ChartAxisType;
use Exceedone\Exment\Enums\ChartOptionType;
use Exceedone\Exment\Enums\ChartType;
use Exceedone\Exment\Enums\DashboardBoxType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\ViewKindType;

class ChartItem implements ItemInterface
{
    use TableItemTrait;

    // @phpstan-ignore-next-line
    protected $dashboard_box;

    // @phpstan-ignore-next-line
    protected $custom_table;

    // @phpstan-ignore-next-line
    protected $custom_view;

    // @phpstan-ignore-next-line
    protected $axis_x;

    // @phpstan-ignore-next-line
    protected $axis_y;

    // @phpstan-ignore-next-line
    protected $chart_type;

    // @phpstan-ignore-next-line
    protected $chart_series;

    // @phpstan-ignore-next-line
    protected $chart_options;

    // @phpstan-ignore-next-line
    protected $chart_axis_label;

    // @phpstan-ignore-next-line
    protected $chart_axis_name;

    // @phpstan-ignore-next-line
    public function __construct($dashboard_box)
    {
        $this->dashboard_box = $dashboard_box;

        $table_id = array_get($this->dashboard_box, 'options.target_table_id');
        $view_id = array_get($this->dashboard_box, 'options.target_view_id');

        // get table and view
        $this->custom_table = CustomTable::getEloquent($table_id);
        $this->custom_view = CustomView::getEloquent($view_id);

        $this->axis_x = array_get($this->dashboard_box, 'options.chart_axisx');
        $this->axis_y = array_get($this->dashboard_box, 'options.chart_axisy');
        $this->chart_type = array_get($this->dashboard_box, 'options.chart_type');
        $this->chart_series = array_get($this->dashboard_box, 'options.chart_series');
        $this->chart_options = array_get($this->dashboard_box, 'options.chart_options')?? [];
        $this->chart_axis_label = array_get($this->dashboard_box, 'options.chart_axis_label')?? [];
        $this->chart_axis_name = array_get($this->dashboard_box, 'options.chart_axis_name')?? [];
    }


    /**
     * get header
     */
    // @phpstan-ignore-next-line
    public function header()
    {
        return $this->tableheader();
    }

    /**
     * get footer
     */
    // @phpstan-ignore-next-line
    public function footer()
    {
        return null;
    }

    /**
     * get html(for display)
     * *this function calls from non-value method. So please escape if not necessary unescape.
     */
    // @phpstan-ignore-next-line
    public function body()
    {
        if (($result = $this->hasPermission()) !== true) {
            return $result;
        }

        if (is_null($this->custom_view)) {
            return null;
        }

        // ECharts multi-series types: pivot a 2-column aggregate view into a matrix.
        // Branch before the single-series fetch below so a multi-series box does not
        // run an extra (unused) aggregate/list query.
        if (ChartType::isMultiSeries($this->chart_type)) {
            $multi = $this->getMultiSeriesData();
            if ($multi === false) {
                return exmtrans('dashboard.message.need_multiseries');
            }
            return view('exment::dashboard.chart.echart_multi', [
                'suuid' => $this->dashboard_box->suuid,
                'chart_type' => $this->chart_type,
                'chart_height' => 300,
                'x_categories' => json_encode($multi['x_categories'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'series_names' => json_encode($multi['series_names'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'matrix' => json_encode($multi['matrix'], JSON_UNESCAPED_SLASHES),
                'chart_axisx' => $multi['axisx_label'],
                'chart_axisy' => $multi['axisy_label'],
                'chart_legend' => in_array(ChartOptionType::LEGEND, $this->chart_options),
                'chart_colors' => json_encode($this->getChartPalette()),
            ])->render();
        }

        if (array_get($this->custom_view, 'view_kind_type') == ViewKindType::AGGREGATE) {
            $result = $this->getAggregateData();
        } else {
            $result = $this->getListData();
        }

        if ($result === false) {
            return exmtrans('dashboard.message.need_setting');
        }

        $axisx_label = $result['axisx_label'];
        $axisy_label = $result['axisy_label'];
        $chart_data = $result['chart_data'];
        $chart_label = $result['chart_label'];

        // ECharts-rendered types: reuse the same data, render through ECharts.
        if (ChartType::isEcharts($this->chart_type)) {
            return view('exment::dashboard.chart.echart', [
                'suuid' => $this->dashboard_box->suuid,
                'chart_type' => $this->chart_type,
                'chart_data' => json_encode($chart_data, JSON_UNESCAPED_SLASHES),
                'chart_labels' => json_encode($chart_label, JSON_UNESCAPED_SLASHES),
                'chart_height' => 300,
                'chart_axisx' => $axisx_label,
                'chart_axisy' => $axisy_label,
                'chart_legend' => in_array(ChartOptionType::LEGEND, $this->chart_options),
                'chart_colors' => json_encode($this->getChartPalette()),
            ])->render();
        }

        return view('exment::dashboard.chart.chart', [
            'suuid' => $this->dashboard_box->suuid,
            'chart_data' => json_encode($chart_data, JSON_UNESCAPED_SLASHES),
            'chart_labels' => json_encode($chart_label, JSON_UNESCAPED_SLASHES),
            'chart_type' => $this->chart_type,
            'chart_height' => 300,
            'chart_axisx_label' => in_array(ChartAxisType::X, $this->chart_axis_label),
            'chart_axisy_label' => in_array(ChartAxisType::Y, $this->chart_axis_label),
            'chart_axisx_name' => in_array(ChartAxisType::X, $this->chart_axis_name),
            'chart_axisy_name' => in_array(ChartAxisType::Y, $this->chart_axis_name),
            'chart_axisx' => $axisx_label,
            'chart_axisy' => $axisy_label,
            'chart_legend' => in_array(ChartOptionType::LEGEND, $this->chart_options),
            'chart_begin_zero' => in_array(ChartOptionType::BEGIN_ZERO, $this->chart_options),
            'chart_color' => json_encode($this->getChartColor(count($chart_data)))
        ])->render();
    }

    /**
     * Get the chart's real rendered data for AI analysis.
     * Works for both aggregate and list(default) views; returns exactly what the
     * chart shows. Returns null when the user lacks permission or there is no data.
     *
     * @return array|null  {title, chart_type, axis_x_label, axis_y_label, labels, values, is_aggregate}
     */
    // @phpstan-ignore-next-line
    public function getInsightData()
    {
        if ($this->hasPermission() !== true) {
            return null;
        }
        if (is_null($this->custom_view)) {
            return null;
        }

        // Aggregate views yield computed measures (sum/count/avg); list(default) views
        // yield raw per-record Y values. AiChatService uses this flag to scan raw values
        // for PII more strictly than aggregated measures.
        $is_aggregate = array_get($this->custom_view, 'view_kind_type') == ViewKindType::AGGREGATE;

        if ($is_aggregate) {
            $result = $this->getAggregateData();
        } else {
            $result = $this->getListData();
        }

        if ($result === false) {
            return null;
        }

        $labels = collect($result['chart_label'])->values()->map(function ($v) {
            return is_scalar($v) ? (string) $v : $v;
        })->all();
        $values = collect($result['chart_data'])->values()->map(function ($v) {
            return is_numeric($v) ? floatval($v) : $v;
        })->all();

        return [
            'title'        => array_get($this->dashboard_box, 'dashboard_box_view_name'),
            'chart_type'   => $this->chart_type,
            'axis_x_label' => $result['axisx_label'],
            'axis_y_label' => $result['axisy_label'],
            'labels'       => $labels,
            'values'       => $values,
            'is_aggregate' => $is_aggregate,
        ];
    }

    /**
     * get chart data from list-view
     */
    // @phpstan-ignore-next-line
    protected function getListData()
    {
        $view_column_x = CustomViewSummary::getSummaryViewColumn($this->axis_x);
        $view_column_y = CustomViewSummary::getSummaryViewColumn($this->axis_y);

        if (is_nullorempty($view_column_x) || is_nullorempty($view_column_y)) {
            return false;
        }

        // create model for getting data --------------------------------------------------
        $model = $this->custom_table->getValueQuery();

        $this->custom_view->filterModel($model);

        // get data
        $items = $model->get();

        $chart_label = $items->map(function ($val) use ($view_column_x) {
            // if get as CHARTITEM_LABEL, return label.
            if ($view_column_x == Define::CHARTITEM_LABEL) {
                return $val->getLabel();
            }
            return esc_html($view_column_x->column_item->setCustomValue($val)->text());
        });
        $axis_y_name = $view_column_y->custom_column->column_name;
        $chart_data = $items->pluck('value.'.$axis_y_name);

        if ($view_column_x == Define::CHARTITEM_LABEL) {
            $axisx_label = $this->custom_table->table_view_name;
        } else {
            $axisx_label = array_get($view_column_x, 'view_column_name') ?? $view_column_x->column_item->label();
        }

        return [
            'chart_data'    => $chart_data,
            'chart_label'   => $chart_label,
            'axisx_label'   => $axisx_label,
            'axisy_label'   => array_get($view_column_y, 'view_column_name') ?? $view_column_y->column_item->label(),
        ];
    }

    /**
     * get chart data from aggregate-view
     */
    // @phpstan-ignore-next-line
    protected function getAggregateData()
    {
        $view_column_x_list = $this->custom_view->custom_view_columns;
        $view_column_y = CustomViewSummary::getSummaryViewColumn($this->axis_y);

        if (is_nullorempty($view_column_x_list) || count(($view_column_x_list)) == 0 || is_nullorempty($view_column_y)) {
            return false;
        }

        $item_x_list = collect($view_column_x_list)->map(function ($item) {
            $summary_index = ViewKindType::DEFAULT . '_' . $item->id;
            return $item->column_item->options([
                'summary' => true,
                'summary_index' => $summary_index
            ]);
        });
        $item_y = $view_column_y->column_item;

        // create model for getting data --------------------------------------------------
        $query = $this->custom_table->getValueQuery();

        // get data
        $datalist = $this->custom_view->getQuery($query)->get();
        $chart_label = $datalist->map(function ($val) use ($item_x_list) {
            $labels = $item_x_list->map(function ($item_x) use ($val) {
                $item = $item_x->setCustomValue($val);
                return esc_html($item->text());
            });
            return $labels->implode(' ');
        });
        $chart_data = $datalist->pluck($item_y->uniqueName());

        // get item label
        $axisx_label = collect($view_column_x_list)->map(function ($item) {
            return array_get($item, 'view_column_name')?? $item->column_item->label();
        })->implode(' ');

        return [
            'chart_data'    => $chart_data,
            'chart_label'   => $chart_label,
            'axisx_label'   => $axisx_label,
            'axisy_label'   => array_get($view_column_y, 'view_column_name')?? $item_y->label(),
        ];
    }

    /**
     * Build pivoted multi-series data from a 2-column aggregate view.
     * Group-by column #1 => X axis categories, column #2 => series (legend),
     * the summary measure (chart_axisy) => each cell value.
     *
     * Returns false when the view is not aggregate, has fewer than 2 group-by
     * columns, or has no measure selected.
     *
     * @return array|false {x_categories[], series_names[], matrix[seriesIdx][xIdx], axisx_label, axisy_label}
     */
    // @phpstan-ignore-next-line
    protected function getMultiSeriesData()
    {
        if (array_get($this->custom_view, 'view_kind_type') != ViewKindType::AGGREGATE) {
            return false;
        }

        $view_column_x_list = collect($this->custom_view->custom_view_columns)->values();
        $view_column_y = CustomViewSummary::getSummaryViewColumn($this->axis_y);

        // need at least 2 group-by columns (X + series) and a measure
        if ($view_column_x_list->count() < 2 || is_nullorempty($view_column_y)) {
            return false;
        }

        // resolve which group-by column is the "series" (legend) split. chart_series
        // holds a "0_{id}" key; fall back to the 2nd column for boxes saved before
        // the selector existed.
        $series_pos = 1;
        if (!is_nullorempty($this->chart_series)) {
            foreach ($view_column_x_list as $pos => $col) {
                if ((ViewKindType::DEFAULT . '_' . $col->id) === $this->chart_series) {
                    $series_pos = $pos;
                    break;
                }
            }
        }
        // X axis = first group-by column that is not the series column
        $x_pos = null;
        foreach ($view_column_x_list as $pos => $col) {
            if ($pos !== $series_pos) {
                $x_pos = $pos;
                break;
            }
        }
        if ($x_pos === null) {
            return false;
        }

        // mirror getAggregateData()'s summary item setup for the group-by columns
        $item_list = $view_column_x_list->map(function ($item) {
            $summary_index = ViewKindType::DEFAULT . '_' . $item->id;
            return $item->column_item->options([
                'summary' => true,
                'summary_index' => $summary_index,
            ]);
        });
        $item_x = $item_list[$x_pos];
        $item_series = $item_list[$series_pos];
        $item_y = $view_column_y->column_item;

        $query = $this->custom_table->getValueQuery();
        $datalist = $this->custom_view->getQuery($query)->get();

        // extract three parallel arrays: x text, series text, measure value
        $x_texts = $datalist->map(function ($val) use ($item_x) {
            return esc_html($item_x->setCustomValue($val)->text());
        })->all();
        $series_texts = $datalist->map(function ($val) use ($item_series) {
            return esc_html($item_series->setCustomValue($val)->text());
        })->all();
        $y_values = $datalist->pluck($item_y->uniqueName())->all();

        // unique categories / series, preserving first-seen order
        $x_categories = collect($x_texts)->unique()->values();
        $series_names = collect($series_texts)->unique()->values();

        // dense matrix [seriesIndex][xIndex], missing combos default to 0
        $matrix = [];
        foreach ($series_names as $s_idx => $s) {
            $matrix[$s_idx] = array_fill(0, $x_categories->count(), 0);
        }
        for ($i = 0; $i < count($y_values); $i++) {
            $x_idx = $x_categories->search($x_texts[$i]);
            $s_idx = $series_names->search($series_texts[$i]);
            if ($x_idx === false || $s_idx === false) {
                continue;
            }
            $matrix[$s_idx][$x_idx] = is_numeric($y_values[$i]) ? floatval($y_values[$i]) : 0;
        }

        $axisx_label = array_get($view_column_x_list[$x_pos], 'view_column_name') ?? $item_x->label();
        $axisy_label = array_get($view_column_y, 'view_column_name') ?? $item_y->label();

        return [
            'x_categories' => $x_categories->all(),
            'series_names' => $series_names->all(),
            'matrix'       => $matrix,
            'axisx_label'  => $axisx_label,
            'axisy_label'  => $axisy_label,
        ];
    }

    /**
     * set laravel admin embeds option
     */
    // @phpstan-ignore-next-line
    public static function setAdminOptions(&$form, $dashboard)
    {
        $form->select('chart_type', exmtrans("dashboard.dashboard_box_options.chart_type"))
                ->required()
                ->options(ChartType::transArray("chart.chart_type_options"));

        // get only has summaryview
        $model = CustomTable::query();
        $tables = CustomTable::filterList($model, ['permissions' => Permission::AVAILABLE_VIEW_CUSTOM_VALUE])
            ->pluck('table_view_name', 'id');
        $form->select('target_table_id', exmtrans("dashboard.dashboard_box_options.target_table_id"))
            ->required()
            ->options($tables)
            ->attribute([
                'data-linkage' => json_encode(['options_target_view_id' => admin_urls('dashboardbox', 'table_views', DashboardBoxType::CHART)]),
                'data-linkage-expand' => json_encode(['dashboard_suuid' => $dashboard->suuid])
            ]);

        $form->select('target_view_id', exmtrans("dashboard.dashboard_box_options.target_view_id"))
            ->required()
            ->options(function ($value, $field, $model) use ($dashboard) {
                return ChartItem::getCustomViewSelectOptions($value, $field, $model, $dashboard);
            })
            ->loads(
                ['options_chart_axisx', 'options_chart_axisy', 'options_chart_series'],
                [admin_url('dashboardbox/chart_axis').'/x', admin_url('dashboardbox/chart_axis').'/y', admin_url('dashboardbox/chart_axis').'/series']
            );

        // link to manual
        $form->descriptionHtml(sprintf(exmtrans("chart.help.chartitem_manual"), getManualUrl('dashboard?id='.exmtrans('chart.chartitem_manual'))));

        $form->select('chart_axisx', exmtrans("dashboard.dashboard_box_options.chart_axisx"))
            ->required()
            ->default(Define::CHARTITEM_LABEL)
            ->options(function ($value, $model) {
                $target_view_id = array_get(request()->all(), 'options.target_view_id') ?? array_get($model->data(), 'target_view_id');
                if (!isset($target_view_id)) {
                    return [];
                }

                $custom_view = CustomView::getEloquent($target_view_id);
                if (!isset($custom_view)) {
                    return [];
                }

                $options = $custom_view->getViewColumnsSelectOptions(false);
                return array_column($options, 'text', 'id');
            });

        $form->select('chart_axisy', exmtrans("dashboard.dashboard_box_options.chart_axisy"))
            ->required()
            ->options(function ($value, $model) {
                $target_view_id = array_get(request()->all(), 'options.target_view_id') ?? array_get($model->data(), 'target_view_id');
                if (!isset($target_view_id)) {
                    return [];
                }

                $custom_view = CustomView::getEloquent($target_view_id);
                if (!isset($custom_view)) {
                    return [];
                }

                $options = $custom_view->getViewColumnsSelectOptions(true);
                return array_column($options, 'text', 'id');
            });

        // series column: only used by multi-series charts. Toggled by JS below.
        $form->select('chart_series', exmtrans("dashboard.dashboard_box_options.chart_series"))
            ->help(exmtrans('dashboard.message.need_multiseries'))
            ->options(function ($value, $model) {
                $target_view_id = array_get(request()->all(), 'options.target_view_id') ?? array_get($model->data(), 'target_view_id');
                if (!isset($target_view_id)) {
                    return [];
                }

                $custom_view = CustomView::getEloquent($target_view_id);
                if (!isset($custom_view)) {
                    return [];
                }

                $options = $custom_view->getChartSeriesSelectOptions();
                return array_column($options, 'text', 'id');
            });

        $form->checkbox('chart_axis_label', exmtrans("dashboard.dashboard_box_options.chart_axis_label"))
            ->options([
                1 => exmtrans("dashboard.dashboard_box_options.chart_axisx_short"),
                2 => exmtrans("dashboard.dashboard_box_options.chart_axisy_short")])
        ;
        $form->checkbox('chart_axis_name', exmtrans("dashboard.dashboard_box_options.chart_axis_name"))
        ->options([
                1 => exmtrans("dashboard.dashboard_box_options.chart_axisx_short"),
                2 => exmtrans("dashboard.dashboard_box_options.chart_axisy_short")])
        ;
        $form->checkbox('chart_options', exmtrans("dashboard.dashboard_box_options.chart_options"))
        ->options([
                1 => exmtrans("dashboard.dashboard_box_options.chart_legend"),
                2 => exmtrans("dashboard.dashboard_box_options.chart_begin_zero")])
        ;
        $legendTypesJson = json_encode(ChartType::legendTypes());
        $multiTypesJson = json_encode(ChartType::multiSeriesTypes());
        $script = <<<EOT
        // types showing the "legend" option (circular + multi-series); the rest show "begin at zero"
        var exmentLegendCharts = $legendTypesJson;
        // types needing a 2nd group-by column split into series (show the series select)
        var exmentMultiCharts = $multiTypesJson;
        function setChartOptions(val) {
            if (exmentLegendCharts.indexOf(val) >= 0) {
                $('#chart_options > .icheck:nth-child(1)').show();
                $('#chart_options > .icheck:nth-child(2)').hide();
            } else {
                $('#chart_options > .icheck:nth-child(1)').hide();
                $('#chart_options > .icheck:nth-child(2)').show();
            }
            // series column select: only for multi-series charts
            $('.options_chart_series').closest('.form-group').toggle(exmentMultiCharts.indexOf(val) >= 0);
        }
        setChartOptions($('.options_chart_type').val());

        $(document).off('change.exment_dashboard', ".options_chart_type");
        $(document).on('change.exment_dashboard', ".options_chart_type", function () {
            setChartOptions($(this).val());
        });
EOT;
        Admin::script($script);
    }

    /**
     * saving event
     */
    // @phpstan-ignore-next-line
    public static function saving(&$form)
    {
        // except fields not visible
        $options = $form->options;
        $chart_type = array_get($options, 'chart_type');
        $chart_options = array_get($options, 'chart_options')?? [];
        $new_options = [];
        if (ChartType::isCircular($chart_type) || ChartType::isMultiSeries($chart_type)) {
            if (ChartType::isCircular($chart_type)) {
                $options['chart_axis_label'] = [];
                $options['chart_axis_name'] = [];
            }
            foreach ($chart_options as $chart_option) {
                if ($chart_option == ChartOptionType::LEGEND) {
                    $new_options[] = $chart_option;
                }
            }
        } else {
            foreach ($chart_options as $chart_option) {
                if ($chart_option == ChartOptionType::BEGIN_ZERO) {
                    $new_options[] = $chart_option;
                }
            }
        }
        $options['chart_options'] = $new_options;
        $form->options = $options;
    }

    /**
     * get chart color array.
     *
     * @return array Chart color array
     */
    // @phpstan-ignore-next-line
    protected function getChartColor($datacnt)
    {
        $chart_color = config('exment.chart_backgroundColor');
        $chart_color = stringToArray(empty($chart_color) ? 'red' : $chart_color);

        if ($this->chart_type == ChartType::PIE) {
            $colors = [];
            for ($i = 0; $i < $datacnt; $i++) {
                if (count($colors) >= $datacnt) {
                    break;
                }

                $colors[] = $chart_color[$i % count($chart_color)];
            }
            return $colors;
        } else {
            return (count($chart_color) > 0) ? $chart_color[0] : '';
        }
    }

    /**
     * Get a color palette (array) for ECharts charts.
     * Falls back to a built-in multi-color palette so ECharts charts look good
     * even when only a single config color is set.
     *
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function getChartPalette()
    {
        $chart_color = config('exment.chart_backgroundColor');
        // guard null before stringToArray (config may be unset) — avoids a PHP 8.1+
        // deprecation on string ops over null; empty falls through to the palette below.
        $chart_color = is_nullorempty($chart_color) ? [] : stringToArray($chart_color);

        // need at least a few colors for circular/multi-slice charts
        if (count($chart_color) < 3) {
            return [
                '#5b8ff9', '#5ad8a6', '#5d7092', '#f6bd16', '#e8684a',
                '#6dc8ec', '#9270ca', '#ff9d4d', '#269a99', '#ff99c3',
            ];
        }
        return $chart_color;
    }

    // @phpstan-ignore-next-line
    public static function getItem(...$args)
    {
        list($dashboard_box) = $args + [null];
        return new self($dashboard_box);
    }
}
