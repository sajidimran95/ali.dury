@extends('layouts.app')
@section('title', __('lang_v1.sales_details'))

@section('css')
    <link rel="stylesheet" href="{{ asset('css/product-list-metrics.css?v=' . ($asset_v ?? '') . '&plm=7') }}">
    <style>
        .sales-details-toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            margin: 0 0 16px;
        }
        .sales-details-filter-btn {
            border: 1px solid #d0d7e2;
            background: #fff;
            color: #1e293b;
            border-radius: 8px;
            padding: 7px 14px;
            font-weight: 600;
            font-size: 13px;
        }
        .sales-details-filter-btn.is-active {
            background: #2563eb;
            border-color: #2563eb;
            color: #fff;
        }
        .sales-details-export {
            margin-left: auto;
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .sales-details-export a {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        #sales_details_metrics.product-list-dash .product-list-metrics,
        #sales_details_metrics.product-list-dash .inv-metric-row {
            grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
        }
        @media (max-width: 768px) {
            #sales_details_metrics.product-list-dash .product-list-metrics,
            #sales_details_metrics.product-list-dash .inv-metric-row {
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            }
        }
        #sales_details_table tbody tr {
            cursor: pointer;
        }
        #sales_details_table .sales-details-invoice-link {
            font-weight: 600;
        }
    </style>
@endsection

@section('content')
    <section class="content-header product-list-header no-print">
        <div class="product-list-header__row">
            <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black product-list-header__title">
                @lang('lang_v1.sales_details')
                <span id="sales_details_selected_range" class="tw-text-gray-600 tw-font-normal tw-text-base">{{ @format_date(\Carbon\Carbon::now()->subDays(29)) }} ~ {{ @format_date(\Carbon\Carbon::now()) }}</span>
            </h1>
        </div>
    </section>

    <section class="content no-print">
        <div class="product-list-dash inv-dash" id="sales_details_metrics">
            <div class="inv-metric-row product-list-metrics">
                <div class="inv-metric inv-metric--violet">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_many_sales')</div>
                        <div class="inv-metric__value" id="sales_details_invoice_count">0</div>
                        <div class="inv-metric__hint">@lang('lang_v1.invoices')</div>
                    </div>
                </div>
                <div class="inv-metric inv-metric--blue">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_much_sales')</div>
                        <div class="inv-metric__value">
                            <span class="display_currency" id="sales_details_total_sales" data-currency_symbol="true" data-orig-value="0">0</span>
                        </div>
                        <div class="inv-metric__hint">@lang('sale.total_amount')</div>
                    </div>
                </div>
                <div class="inv-metric inv-metric--teal">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_many_paid')</div>
                        <div class="inv-metric__value" id="sales_details_paid_count">0</div>
                        <div class="inv-metric__hint">@lang('lang_v1.paid')</div>
                    </div>
                </div>
                <div class="inv-metric inv-metric--teal">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_much_paid')</div>
                        <div class="inv-metric__value">
                            <span class="display_currency" id="sales_details_total_paid" data-currency_symbol="true" data-orig-value="0">0</span>
                        </div>
                        <div class="inv-metric__hint">@lang('lang_v1.paid')</div>
                    </div>
                </div>
                <div class="inv-metric inv-metric--amber">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_many_outstanding')</div>
                        <div class="inv-metric__value" id="sales_details_outstanding_count">0</div>
                        <div class="inv-metric__hint">@lang('lang_v1.outstanding')</div>
                    </div>
                </div>
                <div class="inv-metric inv-metric--amber">
                    <div>
                        <div class="inv-metric__label">@lang('lang_v1.how_much_outstanding')</div>
                        <div class="inv-metric__value">
                            <span class="display_currency" id="sales_details_total_outstanding" data-currency_symbol="true" data-orig-value="0">0</span>
                        </div>
                        <div class="inv-metric__hint">@lang('lang_v1.outstanding')</div>
                    </div>
                </div>
            </div>
        </div>

        @component('components.filters', ['title' => __('report.filters')])
            <div class="col-md-3">
                <div class="form-group">
                    {!! Form::label('sales_details_location_id', __('purchase.business_location') . ':') !!}
                    {!! Form::select('sales_details_location_id', $business_locations, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all'), 'id' => 'sales_details_location_id']) !!}
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    {!! Form::label('sales_details_customer_id', __('contact.customer') . ':') !!}
                    {!! Form::select('sales_details_customer_id', $customers, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all'), 'id' => 'sales_details_customer_id']) !!}
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    {!! Form::label('sales_details_date_range', __('report.date_range') . ':') !!}
                    {!! Form::text('sales_details_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly', 'id' => 'sales_details_date_range']) !!}
                </div>
            </div>
        @endcomponent

        <div class="sales-details-toolbar">
            <button type="button" class="sales-details-filter-btn is-active" data-filter="all">@lang('lang_v1.all')</button>
            <button type="button" class="sales-details-filter-btn" data-filter="paid">@lang('lang_v1.paid')</button>
            <button type="button" class="sales-details-filter-btn" data-filter="outstanding">@lang('lang_v1.outstanding')</button>
            <div class="sales-details-export">
                <a href="#" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-sm" id="sales_details_export_csv">
                    <i class="fa fa-file-csv"></i> CSV
                </a>
                <a href="#" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-sm" id="sales_details_export_excel">
                    <i class="fa fa-file-excel"></i> Excel
                </a>
            </div>
        </div>

        @component('components.widget', ['class' => 'box-primary', 'title' => __('lang_v1.sales_details')])
            <table class="table table-bordered table-striped ajax_view" id="sales_details_table">
                <thead>
                    <tr>
                        <th>@lang('messages.date')</th>
                        <th>@lang('sale.invoice_no')</th>
                        <th>@lang('sale.customer_name')</th>
                        <th>Bill to Name</th>
                        <th>@lang('lang_v1.contact_no')</th>
                        <th>@lang('sale.location')</th>
                        <th>@lang('sale.payment_status')</th>
                        <th>@lang('lang_v1.how_much_sales')</th>
                        <th>@lang('sale.total_paid')</th>
                        <th>@lang('lang_v1.outstanding')</th>
                    </tr>
                </thead>
                <tbody></tbody>
                <tfoot>
                    <tr class="bg-gray font-17 footer-total text-center">
                        <td colspan="7"><strong>@lang('sale.total'):</strong></td>
                        <td><span class="display_currency" id="sales_details_footer_sales" data-currency_symbol="true" data-orig-value="0">0</span></td>
                        <td><span class="display_currency" id="sales_details_footer_paid" data-currency_symbol="true" data-orig-value="0">0</span></td>
                        <td><span class="display_currency" id="sales_details_footer_outstanding" data-currency_symbol="true" data-orig-value="0">0</span></td>
                    </tr>
                </tfoot>
            </table>
        @endcomponent
    </section>
@endsection

@section('javascript')
    <script type="text/javascript">
        $(document).ready(function() {
            var paymentFilter = 'all';
            var startLast30 = moment().subtract(29, 'days');
            var endLast = moment();

            function currentFilters() {
                var data = {
                    payment_filter: paymentFilter,
                    location_id: $('#sales_details_location_id').val() || '',
                    customer_id: $('#sales_details_customer_id').val() || ''
                };
                if ($('#sales_details_date_range').val()) {
                    var picker = $('#sales_details_date_range').data('daterangepicker');
                    data.start_date = picker.startDate.format('YYYY-MM-DD');
                    data.end_date = picker.endDate.format('YYYY-MM-DD');
                }
                return data;
            }

            function updateDateRangeHeading(start, end) {
                if (start && end) {
                    $('#sales_details_selected_range').text(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                } else {
                    $('#sales_details_selected_range').text('');
                }
            }

            function updateTotals(totals) {
                totals = totals || {};
                var sales = parseFloat(totals.sales || 0);
                var paid = parseFloat(totals.paid || 0);
                var outstanding = parseFloat(totals.outstanding || 0);
                $('#sales_details_invoice_count').text(totals.invoice_count || 0);
                $('#sales_details_paid_count').text(totals.paid_count || 0);
                $('#sales_details_outstanding_count').text(totals.outstanding_count || 0);
                $('#sales_details_total_sales, #sales_details_footer_sales').data('orig-value', sales).attr('data-orig-value', sales).text(sales);
                $('#sales_details_total_paid, #sales_details_footer_paid').data('orig-value', paid).attr('data-orig-value', paid).text(paid);
                $('#sales_details_total_outstanding, #sales_details_footer_outstanding').data('orig-value', outstanding).attr('data-orig-value', outstanding).text(outstanding);
                if (typeof __currency_convert_recursively === 'function') {
                    __currency_convert_recursively($('#sales_details_metrics'));
                    __currency_convert_recursively($('#sales_details_table tfoot'));
                }
            }

            function exportUrl(format) {
                var params = $.param($.extend({ format: format }, currentFilters()));
                return '{{ action([\App\Http\Controllers\SalesDetailsReportController::class, 'export']) }}?' + params;
            }

            $('#sales_details_date_range').daterangepicker(
                $.extend(true, {}, dateRangeSettings, { startDate: startLast30, endDate: endLast }),
                function(start, end) {
                    updateDateRangeHeading(start, end);
                    sales_details_table.ajax.reload();
                }
            );
            $('#sales_details_date_range').on('cancel.daterangepicker', function() {
                $('#sales_details_date_range').val('');
                updateDateRangeHeading(null, null);
                sales_details_table.ajax.reload();
            });

            sales_details_table = $('#sales_details_table').DataTable({
                processing: true,
                serverSide: true,
                buttons: [],
                aaSorting: [[0, 'desc']],
                ajax: {
                    url: '{{ action([\App\Http\Controllers\SalesDetailsReportController::class, 'data']) }}',
                    data: function(d) {
                        $.extend(d, currentFilters());
                    }
                },
                columns: [
                    { data: 'transaction_date', name: 'transactions.transaction_date' },
                    { data: 'invoice_no', name: 'transactions.invoice_no' },
                    { data: 'customer_name', name: 'customer_name' },
                    { data: 'bill_to_name', name: 'transactions.invoice_bill_name' },
                    { data: 'mobile', name: 'contacts.mobile' },
                    { data: 'location_name', name: 'bl.name' },
                    { data: 'payment_status', name: 'transactions.payment_status' },
                    { data: 'final_total', name: 'transactions.final_total' },
                    { data: 'total_paid', name: 'total_paid', searchable: false },
                    { data: 'outstanding', name: 'outstanding', searchable: false }
                ],
                fnDrawCallback: function() {
                    __currency_convert_recursively($('#sales_details_table'));
                }
            });

            sales_details_table.on('xhr.dt', function(e, settings, json) {
                if (json && json.totals) {
                    updateTotals(json.totals);
                }
            });

            $(document).on('click', '.sales-details-filter-btn', function() {
                $('.sales-details-filter-btn').removeClass('is-active');
                $(this).addClass('is-active');
                paymentFilter = $(this).data('filter') || 'all';
                sales_details_table.ajax.reload();
            });

            $(document).on('change', '#sales_details_location_id, #sales_details_customer_id', function() {
                sales_details_table.ajax.reload();
            });

            $('#sales_details_export_csv').on('click', function(e) {
                e.preventDefault();
                window.location = exportUrl('csv');
            });
            $('#sales_details_export_excel').on('click', function(e) {
                e.preventDefault();
                window.location = exportUrl('xlsx');
            });
        });
    </script>
@endsection
