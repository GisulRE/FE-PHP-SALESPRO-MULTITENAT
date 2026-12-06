@extends('layout.main') @section('content')
    @if (empty($list_products))
        <div class="alert alert-danger alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert"
                aria-label="Close"><span
                    aria-hidden="true">&times;</span></button>{{ 'No Data exist between this date range!' }}</div>
    @endif
    @if (session()->has('not_permitted'))
        <div class="alert alert-danger alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert"
                aria-label="Close"><span aria-hidden="true">&times;</span></button>{{ session()->get('not_permitted') }}
        </div>
    @endif

    <section class="forms">
        <div class="container-fluid">
            <div class="card">
                <div class="card-header mt-2">
                    <h3 class="text-center">Informe de Producto por Precios</h3>
                </div>
                {!! Form::open(['route' => 'report.productdetail', 'method' => 'post', 'id' => 'filter_form']) !!}
                <div class="row mb-3 mt-3">
                    <div class="col-md-5 offset-md-1">
                        <div class="form-group row">
                            <label class="d-tc mt-2"><strong>{{ trans('file.Choose Warehouse') }}</strong> &nbsp;</label>
                            <div class="d-tc" style="width: 60%;">
                                <select id="warehouse_id" name="warehouse_id" class="selectpicker form-control" data-live-search="true" onchange="$('#filter_form').submit();">
                                    <option value="0" {{ (!isset($warehouse_id) || $warehouse_id == 0) ? 'selected' : '' }}>{{ trans('file.All Warehouse') }} (Consolidado)</option>
                                    @if(isset($lims_warehouse_list))
                                        @foreach ($lims_warehouse_list as $warehouse)
                                            <option value="{{ $warehouse->id }}" {{ (isset($warehouse_id) && $warehouse_id == $warehouse->id) ? 'selected' : '' }}>{{ $warehouse->name }}</option>
                                        @endforeach
                                    @endif
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5 text-right pr-4">
                        <button type="button" class="btn btn-info" data-toggle="modal" data-target="#recalculate-cost-modal">
                            <i class="dripicons-clockwise"></i> Recalcular Costo Promedio (CPP)
                        </button>
                    </div>
                </div>
                {!! Form::close() !!}
            </div>
        </div>
        <div class="table-responsive mb-4">
            <table id="report-table" class="table table-hover">
                <thead>
                    <tr>
                        <th class="not-exported"></th>
                        <th>Codigo</th>
                        <th style="width: 200px;">Producto</th>
                        <th>Categoria</th>
                        <th>Costo</th>
                        <th>Precio Defecto</th>
                        <th>Precio A</th>
                        <th>Precio B</th>
                        <th>Precio C</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($list_products as $key => $item)
                        <tr>
                            <td>{{ $key }}</td>
                            <td>{{ $item->code }}</td>
                            <td>{{ $item->name }}</td>
                            <td>{{ $item->category->name }}</td>
                            <td>{{ number_format((float)$item->cost, 4, '.', '') }}</td>
                            <td>{{ $item->price }}</td>
                            <td>{{ $item->price_a }}</td>
                            <td>{{ $item->price_b }}</td>
                            <td>{{ $item->price_c }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <!-- Modal Recalcular Costo Promedio -->
    <div id="recalculate-cost-modal" tabindex="-1" role="dialog" aria-labelledby="recalculateModalLabel" aria-hidden="true" class="modal fade text-left">
        <div role="document" class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 id="recalculateModalLabel" class="modal-title"><i class="dripicons-clockwise"></i> Recálculo de Costo Promedio Ponderado (CPP)</h5>
                    <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
                </div>
                <div class="modal-body">
                    <p class="italic"><small>Esta acción recalculará el Costo Promedio Ponderado a 4 decimales según las compras registradas en el período seleccionado.</small></p>
                    <form id="recalculate-cost-form">
                        <div class="form-group">
                            <label><strong>Almacén *</strong></label>
                            <select id="modal_warehouse_id" name="warehouse_id" class="form-control selectpicker" data-live-search="true">
                                <option value="all">Todos los Almacenes</option>
                                @if(isset($lims_warehouse_list))
                                    @foreach ($lims_warehouse_list as $warehouse)
                                        <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                    @endforeach
                                @endif
                            </select>
                        </div>
                        <div class="form-group">
                            <label><strong>Período de Análisis *</strong></label>
                            <select id="modal_range_type" name="range_type" class="form-control">
                                <option value="30" selected>Últimos 30 días (Por defecto)</option>
                                <option value="60">Últimos 60 días</option>
                                <option value="month">Mes en curso</option>
                                <option value="all">Histórico completo</option>
                                <option value="custom">Rango personalizado</option>
                            </select>
                        </div>
                        <div id="custom-range-fields" style="display: none;">
                            <div class="row">
                                <div class="col-md-6 form-group">
                                    <label><strong>Fecha Inicio *</strong></label>
                                    <input type="date" id="modal_start_date" name="start_date" class="form-control" value="{{ date('Y-m-d', strtotime('-30 days')) }}">
                                </div>
                                <div class="col-md-6 form-group">
                                    <label><strong>Fecha Fin *</strong></label>
                                    <input type="date" id="modal_end_date" name="end_date" class="form-control" value="{{ date('Y-m-d') }}">
                                </div>
                            </div>
                        </div>
                        <div id="recalculate-alert" class="alert d-none"></div>
                        <div class="form-group text-right">
                            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
                            <button type="submit" id="btn-recalculate-submit" class="btn btn-primary">
                                <span id="spinner-recalc" class="spinner-border spinner-border-sm d-none" role="status" aria-hidden="true"></span>
                                Recalcular Ahora
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script type="text/javascript">
        $("ul#report").siblings('a').attr('aria-expanded', 'true');
        $("ul#report").addClass("show");
        $("ul#report #product-detail-report-menu").addClass("active");

        $('#report-table').DataTable({
            "order": [],
            'language': {
                'lengthMenu': '_MENU_ {{ trans('file.records per page') }}',
                "info": '<small>{{ trans('file.Showing') }} _START_ - _END_ (_TOTAL_)</small>',
                "search": '{{ trans('file.Search') }}',
                'paginate': {
                    'previous': '<i class="dripicons-chevron-left"></i>',
                    'next': '<i class="dripicons-chevron-right"></i>'
                }
            },
            'columnDefs': [{
                    "orderable": false,
                    'targets': 0
                },
                {
                    'render': function(data, type, row, meta) {
                        if (type === 'display') {
                            data =
                                '<div class="checkbox"><input type="checkbox" class="dt-checkboxes"><label></label></div>';
                        }

                        return data;
                    },
                    'checkboxes': {
                        'selectRow': true,
                        'selectAllRender': '<div class="checkbox"><input type="checkbox" class="dt-checkboxes"><label></label></div>'
                    },
                    'targets': [0]
                }
            ],
            'select': {
                style: 'multi',
                selector: 'td:first-child'
            },
            'lengthMenu': [
                [10, 25, 50, -1],
                [10, 25, 50, "Todos"]
            ],
            dom: '<"row"lfB>rtip',
            buttons: [{
                    extend: 'pdf',
                    text: '{{ trans('file.PDF') }}',
                    exportOptions: {
                        columns: ':visible:not(.not-exported)',
                    },
                    action: function(e, dt, button, config) {
                        datatable_sum(dt, true);
                        $.fn.dataTable.ext.buttons.pdfHtml5.action.call(this, e, dt, button, config);
                        datatable_sum(dt, false);
                    },
                    footer: true
                },
                {
                    extend: 'excel',
                    text: '<span class="fa fa-file-excel-o"> Excel</span>',
                    exportOptions: {
                        columns: ':visible:not(.not-exported)',
                    }
                },
                {
                    extend: 'csv',
                    text: '{{ trans('file.CSV') }}',
                    exportOptions: {
                        columns: ':visible:not(.not-exported)',
                    },
                    action: function(e, dt, button, config) {
                        datatable_sum(dt, true);
                        $.fn.dataTable.ext.buttons.csvHtml5.action.call(this, e, dt, button, config);
                        datatable_sum(dt, false);
                    },
                    footer: true
                },
                {
                    extend: 'print',
                    text: '{{ trans('file.Print') }}',
                    exportOptions: {
                        columns: ':visible:not(.not-exported)',
                    },
                    action: function(e, dt, button, config) {
                        datatable_sum(dt, true);
                        $.fn.dataTable.ext.buttons.print.action.call(this, e, dt, button, config);
                        datatable_sum(dt, false);
                    },
                    footer: true
                },
                {
                    extend: 'colvis',
                    text: '{{ trans('file.Column visibility') }}',
                    columns: ':gt(0)'
                }
            ],
            drawCallback: function() {
                var api = this.api();
                //datatable_sum(api, false);
            }
        });

        function datatable_sum(dt_selector, is_calling_first) {
            if (dt_selector.rows('.selected').any() && is_calling_first) {
                var rows = dt_selector.rows('.selected').indexes();

                $(dt_selector.column(6).footer()).html(dt_selector.cells(rows, 6, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(7).footer()).html(dt_selector.cells(rows, 7, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(8).footer()).html(dt_selector.cells(rows, 8, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(9).footer()).html(dt_selector.cells(rows, 9, {
                    page: 'current'
                }).data().sum().toFixed(2));
            } else {
                $(dt_selector.column(6).footer()).html(dt_selector.column(6, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(7).footer()).html(dt_selector.column(7, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(8).footer()).html(dt_selector.column(8, {
                    page: 'current'
                }).data().sum().toFixed(2));
                $(dt_selector.column(9).footer()).html(dt_selector.column(9, {
                    page: 'current'
                }).data().sum().toFixed(2));
            }
        }

        $('#modal_range_type').on('change', function() {
            if ($(this).val() === 'custom') {
                $('#custom-range-fields').slideDown();
            } else {
                $('#custom-range-fields').slideUp();
            }
        });

        $('#recalculate-cost-form').on('submit', function(e) {
            e.preventDefault();
            var $btn = $('#btn-recalculate-submit');
            var $spinner = $('#spinner-recalc');
            var $alert = $('#recalculate-alert');

            $btn.prop('disabled', true);
            $spinner.removeClass('d-none');
            $alert.addClass('d-none').removeClass('alert-success alert-danger');

            var postData = {
                _token: "{{ csrf_token() }}",
                warehouse_id: $('#modal_warehouse_id').val(),
                range_type: $('#modal_range_type').val(),
                start_date: $('#modal_start_date').val(),
                end_date: $('#modal_end_date').val()
            };

            $.ajax({
                url: "{{ route('report.recalculateCosts') }}",
                type: "POST",
                data: postData,
                dataType: "json",
                success: function(response) {
                    $btn.prop('disabled', false);
                    $spinner.addClass('d-none');
                    if (response.success) {
                        var msg = response.message || 'Costo promedio recalculado exitosamente.';
                        if (response.data) {
                            msg += ' (' + response.data.updated_warehouse_records + ' registros de almacén actualizados, ' + response.data.updated_products + ' productos consolidados)';
                        }
                        $alert.removeClass('d-none').addClass('alert-success').text(msg);
                        setTimeout(function() {
                            location.reload();
                        }, 1200);
                    } else {
                        $alert.removeClass('d-none').addClass('alert-danger').text(response.message || 'Error al recalcular costos.');
                    }
                },
                error: function(xhr) {
                    $btn.prop('disabled', false);
                    $spinner.addClass('d-none');
                    var err = 'Error al comunicarse con el servidor.';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        err = xhr.responseJSON.message;
                    }
                    $alert.removeClass('d-none').addClass('alert-danger').text(err);
                }
            });
        });
    </script>
@endsection
