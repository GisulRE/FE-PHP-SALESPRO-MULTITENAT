@extends('layout.main') @section('content')
    @if (session()->has('message'))
        <div class="alert alert-success alert-dismissible text-center"><button type="button" class="close"
                data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>{!! session()->get('message') !!}
        </div>
    @endif
    @if (session()->has('not_permitted'))
        <div class="alert alert-danger alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert"
                aria-label="Close"><span aria-hidden="true">&times;</span></button>{{ session()->get('not_permitted') }}
        </div>
    @endif

    <section>
        <div class="container-fluid">
            @if (in_array('returns-add', $all_permission))
                <a href="{{ route('return-sale.create') }}" class="btn btn-info"><i class="dripicons-plus"></i>
                    {{ trans('file.Add Return') }}</a>
            @endif
            @if (in_array('notadebcred_siat', $all_permission))
                <button type="button" class="btn btn-info " onclick="modalBuscar()">
                    <i class="dripicons-search"></i> {{ trans('file.Search Sale Siat') }}</a>
                </button>
            @endif
        </div>
        <div class="table-responsive">
            <table id="return-table" class="table return-list">
                <thead>
                    <tr>
                        <th class="not-exported"></th>
                        <th>{{ trans('file.Date') }}</th>
                        <th>{{ trans('file.reference') }}</th>
                        <th>{{ trans('file.Biller') }}</th>
                        <th>{{ trans('file.customer') }}</th>
                        <th>{{ trans('file.Warehouse') }}</th>
                        <th class="text-right">{{ trans('file.grand total') }}</th>
                        <th>{{ trans('file.status') }}</th>
                        <th class="not-exported">{{ trans('file.action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lims_return_all as $key => $return)
                        @php
                            $returnData = [
                                date($general_setting->date_format, strtotime($return->created_at->toDateString())),
                                (string) $return->reference_no,
                                (string) ($return->warehouse->name ?? 'N/A'),
                                (string) ($return->biller->name ?? 'N/A'),
                                (string) ($return->biller->company_name ?? ''),
                                (string) ($return->biller->email ?? ''),
                                (string) ($return->biller->phone_number ?? ''),
                                (string) ($return->biller->address ?? ''),
                                (string) ($return->biller->city ?? ''),
                                (string) ($return->customer->name ?? 'N/A'),
                                (string) ($return->customer->phone_number ?? ''),
                                (string) ($return->customer->address ?? ''),
                                (string) ($return->customer->city ?? ''),
                                (int) $return->id,
                                number_format((float)$return->total_tax, 2, '.', ','),
                                number_format((float)$return->total_discount, 2, '.', ','),
                                number_format((float)$return->total_price, 2, '.', ','),
                                number_format((float)$return->order_tax, 2, '.', ','),
                                (float) $return->order_tax_rate,
                                number_format((float)$return->grand_total, 2, '.', ','),
                                (string) ($return->return_note ?? ''),
                                (string) ($return->staff_note ?? ''),
                                (string) ($return->user->name ?? 'N/A'),
                                (string) ($return->user->email ?? '')
                            ];
                        @endphp
                        <tr class="return-link" data-return="{{ json_encode($returnData) }}">
                            <td>{{ $key }}</td>
                            <td>{{ date($general_setting->date_format, strtotime($return->created_at->toDateString())) . ' ' . $return->created_at->toTimeString() }}</td>
                            <td><strong>{{ $return->reference_no }}</strong></td>
                            <td>{{ $return->biller->name ?? 'N/A' }}</td>
                            <td>{{ $return->customer->name ?? 'N/A' }}</td>
                            <td>{{ $return->warehouse->name ?? 'N/A' }}</td>
                            <td class="grand-total text-right font-weight-bold">{{ number_format((float)$return->grand_total, 2, '.', ',') }}</td>
                            @if ($return->is_active)
                                <td>
                                    <div class="badge badge-success">Activo</div>
                                </td>
                            @else
                                <td>
                                    <div class="badge badge-danger">Anulado</div>
                                </td>
                            @endif
                            <td>
                                <div class="btn-group">
                                    <button type="button" class="btn btn-default btn-sm dropdown-toggle"
                                        data-toggle="dropdown" aria-haspopup="true"
                                        aria-expanded="false">{{ trans('file.action') }}
                                        <span class="caret"></span>
                                        <span class="sr-only">Toggle Dropdown</span>
                                    </button>
                                    <ul class="dropdown-menu edit-options dropdown-menu-right dropdown-default"
                                        user="menu">
                                        <li>
                                            <button type="button" class="btn btn-link view"><i class="fa fa-eye"></i>
                                                {{ trans('file.View') }}</button>
                                        </li>
                                        @if (in_array('notadebcred_siat', $all_permission))
                                            @if ($return->customer_sale_id)
                                                <li>
                                                    <button type="button" class="imprimir-factura-modal btn btn-link"
                                                        data-id="{{ $return->customer_sale_id }}" data-toggle="modal"
                                                        data-target="#imprimir-factura-modal"><i class="fa fa-print"></i>
                                                        Imprimir Nota Crédito/Débito</button>
                                                </li>
                                                @if (optional($return->customerSale)->cuf)
                                                    <li>
                                                        <button type="button" class="consultar-estado-nota-btn btn btn-link"
                                                            data-id="{{ $return->id }}"
                                                            data-cuf="{{ optional($return->customerSale)->cuf }}"
                                                            data-ptoventa="{{ optional($return->customerSale)->codigo_punto_venta ?? 0 }}"
                                                            data-sucursal="{{ optional($return->customerSale)->sucursal ?? 0 }}"
                                                            data-nro-nota="{{ optional($return->customerSale)->nro_factura ?? optional($return->customerSale)->nro_factura_manual ?? '-' }}"
                                                            data-reference="{{ $return->reference_no }}"
                                                            data-venta-ref="{{ optional(optional($return->customerSale)->sale)->reference_no ?? '-' }}"
                                                            data-cliente="{{ optional($return->customerSale)->razon_social ?: ($return->customer->name ?? 'N/A') }}"
                                                            data-nit="{{ optional($return->customerSale)->valor_documento ?? '-' }}"
                                                            data-fecha="{{ date($general_setting->date_format, strtotime($return->created_at->toDateString())) . ' ' . $return->created_at->toTimeString() }}"
                                                            data-total="{{ number_format((float)$return->grand_total, 2, '.', ',') }}">
                                                            <i class="fa fa-search"></i> Consultar Estado SIAT
                                                        </button>
                                                    </li>
                                                @endif
                                                @if ($return->is_active)
                                                    <li>
                                                        <button type="button" class="anula-factura-modal btn btn-link"
                                                            data-id="{{ $return->id }}"
                                                            data-reference="{{ $return->reference_no }}"
                                                            data-fecha="{{ date($general_setting->date_format, strtotime($return->created_at->toDateString())) . ' ' . $return->created_at->toTimeString() }}"
                                                            data-nro-nota="{{ optional($return->customerSale)->nro_factura ?? optional($return->customerSale)->nro_factura_manual ?? '-' }}"
                                                            data-cliente="{{ optional($return->customerSale)->razon_social ?: ($return->customer->name ?? 'N/A') }}"
                                                            data-nit="{{ optional($return->customerSale)->valor_documento ?? '-' }}"
                                                            data-correo="{{ optional($return->customerSale)->email ?: 'Sin correo registrado' }}"
                                                            data-total="{{ number_format((float)$return->grand_total, 2, '.', ',') }}"
                                                            data-cuf-nota="{{ optional($return->customerSale)->cuf ?? '' }}"
                                                            data-venta-ref="{{ optional(optional($return->customerSale)->sale)->reference_no ?? '-' }}"
                                                            data-toggle="modal"
                                                            data-target="#anula-factura-modal"><i
                                                                class="dripicons-trash"></i>
                                                            Anular Nota Fiscal</button>
                                                    </li>
                                                @endif
                                            @endif
                                        @endif
                                        @if (in_array('returns-edit', $all_permission) && $return->customer_sale_id == null && $return->is_active)
                                            <li>
                                                <a href="{{ route('return-sale.edit', $return->id) }}"
                                                    class="btn btn-link"><i class="dripicons-document-edit"></i>
                                                    {{ trans('file.edit') }}</a>
                                            </li>
                                        @endif
                                        <li class="divider"></li>
                                        @if (in_array('returns-delete', $all_permission) && $return->customer_sale_id == null && $return->is_active)
                                            {{ Form::open(['route' => ['return-sale.destroy', $return->id], 'method' => 'DELETE']) }}
                                            <li>
                                                <button type="submit" class="btn btn-link"
                                                    onclick="return confirmDelete()"><i class="dripicons-trash"></i>
                                                    {{ trans('file.delete') }}</button>
                                            </li>
                                            {{ Form::close() }}
                                        @endif

                                    </ul>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="tfoot active">
                    <th></th>
                    <th>{{ trans('file.Total') }}</th>
                    <th></th>
                    <th></th>
                    <th></th>
                    <th></th>
                    <th class="text-right"></th>
                    <th></th>
                    <th></th>
                </tfoot>
            </table>
        </div>
        <div id="return-details" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true"
            class="modal fade text-left">
            <div role="document" class="modal-dialog">
                <div class="modal-content">
                    <div class="container mt-3 pb-2 border-bottom">
                        <div class="row">
                            <div class="col-md-3">
                                <button id="print-btn" type="button" class="btn btn-default btn-sm d-print-none"><i
                                        class="dripicons-print"></i> {{ trans('file.Print') }}</button>
                                {{ Form::open(['route' => 'return-sale.sendmail', 'method' => 'post', 'class' => 'sendmail-form']) }}
                                <input type="hidden" name="return_id">
                                <button class="btn btn-default btn-sm d-print-none"><i class="dripicons-mail"></i>
                                    {{ trans('file.Email') }}</button>
                                {{ Form::close() }}
                            </div>
                            <div class="col-md-6">
                                <h3 id="exampleModalLabel" class="modal-title text-center container-fluid">
                                    {{ $general_setting->site_title }}</h3>
                            </div>
                            <div class="col-md-3">
                                <button type="button" id="close-btn" data-dismiss="modal" aria-label="Close"
                                    class="close d-print-none"><span aria-hidden="true"><i
                                            class="dripicons-cross"></i></span></button>
                            </div>
                            <div class="col-md-12 text-center">
                                <i style="font-size: 15px;">{{ trans('file.Return Details') }}</i>
                            </div>
                        </div>
                    </div>
                    <div id="return-content" class="modal-body">
                    </div>
                    <br>
                    <table class="table table-bordered product-return-list">
                        <thead>
                            <th>#</th>
                            <th>{{ trans('file.product') }}</th>
                            <th>{{ trans('file.Qty') }}</th>
                            <th>{{ trans('file.Unit Price') }}</th>
                            <th>{{ trans('file.Tax') }}</th>
                            <th>{{ trans('file.Discount') }}</th>
                            <th>{{ trans('file.Subtotal') }}</th>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                    <div id="return-footer" class="modal-body"></div>
                </div>
            </div>
        </div>

        <!--  Modal Buscar Facturas SIAT -->
        <div id="searchFacturas" tabindex="-1" role="dialog" aria-labelledby="myLargeModalLabel" aria-hidden="true"
            class="modal fade text-left">
            <div role="document" class="modal-dialog modal-lg">
                <div class="modal-content modal-lg">
                    <div class="modal-header">
                        <h5 id="exampleModalLabel" class="modal-title">Buscar Factura</h5>
                        <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span
                                aria-hidden="true"><i class="dripicons-cross"></i></span></button>
                    </div>
                    <div class="modal-body">
                        <p class="italic">
                            <small>{{ trans('file.The field labels marked with * are required input fields') }}.</small>
                        </p>
                        <div class="row">
                            <div class="form-group col">
                                <label>Documento Sector</label>
                                <select name="documentoSector" id="documentoSector" class="form-control"
                                    title="Seleccionar...">
                                    <option value="1" selected>FACTURA COMPRA/VENTA</option>
                                    <option value="2">FACTURA ALQUILER</option>
                                    <option value="13">FACTURA SERVICIOS BASICOS</option>
                                    <option value="24">NOTA DE CREDITO/DEBITO</option>
                                </select>
                            </div>
                            <div class="form-group col">
                                <label>Fecha inicio</strong> </label>
                                <input type="date" id="fecha_inicio" name="fecha_inicio" class="form-control"
                                    min="{{ date('Y-m-d', strtotime(' -30 day')) }}" value="{{ $fecha_actual }}">
                            </div>
                            <div class="form-group col">
                                <label>Fecha fin</strong> </label>
                                <input type="date" id="fecha_fin" name="fecha_fin" class="form-control"
                                    min="{{ date('Y-m-d', strtotime(' -30 day')) }}"
                                    value="{{ date('Y-m-d', strtotime(' +1 day')) }}">
                            </div>
                        </div>
                        <div class="row">
                            <div class="form-group col">
                                <label>Buscar Por</label>
                                <select name="buscarFiltro" id="buscarFiltro" class="form-control"
                                    title="Seleccionar...">
                                    <option value="razonSocial" selected>Razón Social</option>
                                    <option value="numeroDocumento">Numero NIT/CI</option>
                                </select>
                            </div>
                            <div class="form-group col">
                                <label> &nbsp;</label>
                                <input id="textoBuscar" type="text" class="form-control" name="textoBuscar"
                                    placeholder="Ingrese Nit/CI o Razón Social...">
                            </div>
                        </div>
                        <div class="row">
                            <div class="form-group col">
                                <label>Sucursal *</label>
                                <select name="sucursal" id="sucursal" class="form-control" title="Seleccionar...">
                                    @foreach ($sucursales as $sucursal)
                                        <option value="{{ $sucursal->sucursal }}">{{ $sucursal->sucursal }} |
                                            {{ $sucursal->nombre }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col">
                                <label>Codigo Punto Venta *</label>
                                <select name="codigo_punto_venta" id="codigo_punto_venta"
                                    class="form-control selectpicker" title="Seleccionar...">
                                </select>
                            </div>
                        </div>

                        <div class="form-group mt-3">
                            <input type="submit" value="Buscar" class="btn btn-primary" onclick="filtrarFacturas()">
                        </div>
                        <div class="row">
                            <div class="form-group col">
                                <span>Lista de Facturas Filtradas</span>
                            </div>
                        </div>
                        <div class="table-responsive">
                            @include('layout.partials.spinner-ajax')
                            <table id="facturas_modal" class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Nro Factura</th>
                                        <th>Documento Sector </th>
                                        <th>Nro Documento/NIT</th>
                                        <th>Nombre/Razón Social</th>
                                        <th>Monto</th>
                                        <th>Fecha Emisión </th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <!--  Modal Imprimir Nota Crédito/Débito SIAT -->
        <div id="imprimir-factura-modal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
            aria-hidden="true" class="modal fade text-left">
            <div class="modal-dialog ">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 id="exampleModalLabel" class="modal-title"> Imprimir Nota Crédito/Débito </h5>
                        <button type="button" data-dismiss="modal" aria-label="Close" class="close">
                            <span aria-hidden="true">
                                <i class="dripicons-cross"></i></span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <p class="italic">
                        </p>
                        <object>
                            <embed id="pdfID" type="text/html" width="780" height="450" src="" />
                        </object>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary"
                                data-dismiss="modal">{{ __('file.Close') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <!--  Modal Anular Nota Crédito/Débito SIAT -->
        <div id="anula-factura-modal" tabindex="-1" role="dialog" aria-labelledby="mySmallModalLabel"
            aria-hidden="true" class="modal fade">
            <div role="document" class="modal-dialog modal-dialog-centered" style="max-width: 650px;">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 id="exampleModalLabel" class="modal-title">Anular Nota Crédito/Débito</h5>
                        <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span
                                aria-hidden="true"><i class="dripicons-cross"></i></span></button>
                    </div>
                    <div class="modal-body">
                        <p class="italic"><small>Este proceso anulará la Nota Crédito/Débito ante el Servicio de Impuestos (SIAT).</small></p>
                        <div class="card mb-3">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="fa fa-file-text-o"></i> Datos de la Nota / Factura</h6>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <p class="mb-1"><strong>N° Nota Créd./Déb.:</strong> <span id="modal-ret-nro-nota">-</span></p>
                                        <p class="mb-1"><strong>Referencia:</strong> <span id="modal-ret-reference">-</span></p>
                                        <p class="mb-1"><strong>Venta Origen:</strong> <span id="modal-ret-venta-ref">-</span></p>
                                        <p class="mb-1"><strong>Cliente:</strong> <span id="modal-ret-cliente">-</span></p>
                                    </div>
                                    <div class="col-md-6">
                                        <p class="mb-1"><strong>NIT/CI:</strong> <span id="modal-ret-nit">-</span></p>
                                        <p class="mb-1"><strong>Fecha:</strong> <span id="modal-ret-fecha">-</span></p>
                                        <p class="mb-1"><strong>Total Ajustado:</strong> <span id="modal-ret-total">-</span></p>
                                        <p class="mb-1"><strong>Correo:</strong> <span id="modal-ret-correo">-</span></p>
                                    </div>
                                </div>
                                <hr class="my-2">
                                <p class="mb-0" style="word-break: break-all;"><strong>CUF Nota:</strong> <small id="modal-ret-cuf-nota" class="text-muted">-</small></p>
                            </div>
                        </div>

                        <div class="col-md-12 form-group px-0">
                            <label>Motivo de Anulación *</label>
                            <select id="motivo" class="form-control selectpicker" name="motivo" required
                                data-live-search="true" data-live-search-style="begins"
                                title="Seleccione Motivo de Anulacion...">
                                @foreach ($lims_motivos as $motivo)
                                    <option value="{{ $motivo->codigo_clasificador }}">{{ $motivo->descripcion }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="modal-footer px-0 pb-0">
                            <input type="hidden" name="return_anula_id" required>
                            <button id="btn_submit" class="btn btn-danger"><i class="dripicons-trash"></i> Anular</button>
                            <button type="button" class="btn btn-secondary" data-dismiss="modal">{{ __('file.Close') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <!-- Modal Consultar Estado Nota Crédito/Débito SIAT -->
        <div id="estado-nota-siat-modal" tabindex="-1" role="dialog" aria-labelledby="estadoNotaSiatLabel"
            aria-hidden="true" class="modal fade text-left">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 id="estadoNotaSiatLabel" class="modal-title"><i class="fa fa-search"></i> Estado de Nota de Crédito-Débito en SIAT</h5>
                        <button type="button" data-dismiss="modal" aria-label="Close" class="close">
                            <span aria-hidden="true"><i class="dripicons-cross"></i></span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="card mb-3">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="fa fa-file-text-o"></i> Datos de la Nota</h6>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <p class="mb-1"><strong>N° Nota Créd./Déb.:</strong> <span id="siat-nota-nro">-</span></p>
                                        <p class="mb-1"><strong>Referencia:</strong> <span id="siat-nota-ref">-</span></p>
                                        <p class="mb-1"><strong>Venta Origen:</strong> <span id="siat-nota-venta-ref">-</span></p>
                                        <p class="mb-1"><strong>Cliente:</strong> <span id="siat-nota-cliente">-</span></p>
                                    </div>
                                    <div class="col-md-6">
                                        <p class="mb-1"><strong>NIT/CI:</strong> <span id="siat-nota-nit">-</span></p>
                                        <p class="mb-1"><strong>Fecha:</strong> <span id="siat-nota-fecha">-</span></p>
                                        <p class="mb-1"><strong>Total Ajustado:</strong> <span id="siat-nota-total">-</span></p>
                                        <p class="mb-1"><strong>Estado de la Nota:</strong> <span id="siat-nota-estado-val">-</span></p>
                                    </div>
                                </div>
                                <hr class="my-2">
                                <p class="mb-0" style="word-break: break-all;"><strong>CUF:</strong> <small id="siat-nota-cuf" class="text-muted">-</small></p>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header bg-light d-flex justify-content-between align-items-center">
                                <h6 class="mb-0"><i class="fa fa-cloud"></i> Respuesta en Línea del SIAT</h6>
                                <span id="siat-nota-badge" class="badge badge-secondary">-</span>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-4">
                                        <p class="mb-1"><strong>Código Estado:</strong> <span id="siat-nota-codigo">-</span></p>
                                    </div>
                                    <div class="col-md-4">
                                        <p class="mb-1"><strong>Descripción:</strong> <span id="siat-nota-descripcion">-</span></p>
                                    </div>
                                    <div class="col-md-4">
                                        <p class="mb-1"><strong>Transacción:</strong> <span id="siat-nota-transaccion">-</span></p>
                                    </div>
                                </div>
                                <p class="mb-1 mt-2" style="word-break: break-all;"><strong>Código Recepción:</strong> <span id="siat-nota-recepcion">-</span></p>
                                <div id="siat-nota-mensajes-wrap" class="mt-3" style="display:none;">
                                    <strong>Mensajes de Recepción SIAT:</strong>
                                    <ul id="siat-nota-mensajes" class="mb-0 mt-1 pl-3 text-danger"></ul>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <a id="siat-nota-url-qr" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-primary" style="display:none;"><i class="fa fa-external-link"></i> Ver Nota en SIAT</a>
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">{{ __('file.Close') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </section>
    <script type="text/javascript">
        $("ul#return").siblings('a').attr('aria-expanded', 'true');
        $("ul#return").addClass("show");
        $("ul#return #sale-return-menu").addClass("active");

        var all_permission = <?php echo json_encode($all_permission); ?>;
        var return_id = [];
        $("select[name='sucursal']").val(0);
        $.ajaxSetup({
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            }
        });

        function loadPuntoVenta() {
            var id = $("select[name='sucursal']").val();
            var url = '{{ route('return-sale.getPuntosVenta', ':id') }}';
            url = url.replace(':id', id);
            $("select[name='codigo_punto_venta']").empty();
            $.ajax({
                url: url,
                type: "GET",
                success: function(data) {
                    console.log('Puntos de venta:', data);
                    if (!Array.isArray(data) || data.length === 0) {
                        console.warn('No se encontraron puntos de venta para sucursal ' + id);
                    }
                    for (let i = 0; i < data.length; i++) {
                        $("select[name='codigo_punto_venta']").append('<option value="' + data[i]
                            .codigo_punto_venta + '">' + data[i].codigo_punto_venta + ' - ' + data[
                                i].nombre_punto_venta + '</option>');
                    }
                    $('.selectpicker').selectpicker('refresh');
                },
                error: function(xhr, status, error) {
                    console.error('Error al cargar puntos de venta:', xhr.status, xhr.responseText);
                }
            });
        }

        function confirmDelete() {
            if (confirm("¿Esta seguro de eliminar esto?")) {
                return true;
            }
            return false;
        }

        $(document).off('click', 'tr.return-link td:not(:first-child, :last-child)').on('click', 'tr.return-link td:not(:first-child, :last-child)', function() {
            var returns = $(this).closest('tr').data('return');
            returnDetails(returns);
        });

        $(document).off('click', '.view').on('click', '.view', function(e) {
            e.preventDefault();
            var returns = $(this).closest('tr').data('return');
            returnDetails(returns);
        });

        $("#print-btn").on("click", function() {
            var divToPrint = document.getElementById('return-details');
            var newWin = window.open('', 'Print-Window');
            newWin.document.open();
            newWin.document.write(
                '<link rel="stylesheet" href="/public/vendor/bootstrap/css/bootstrap.min.css" type="text/css"><style type="text/css">@media print {.modal-dialog { max-width: 1000px;} }</style><body onload="window.print()">' +
                divToPrint.innerHTML + '</body>');
            newWin.document.close();
            setTimeout(function() {
                newWin.close();
            }, 10);
        });

        $('#return-table').DataTable({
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
                    'targets': [0, 8]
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
                [10, 25, 50, "All"]
            ],
            dom: '<"row"lfB>rtip',
            buttons: [{
                    extend: 'pdf',
                    text: '{{ trans('file.PDF') }}',
                    exportOptions: {
                        columns: ':visible:Not(.not-exported)',
                        rows: ':visible'
                    },
                    action: function(e, dt, button, config) {
                        datatable_sum(dt, true);
                        $.fn.dataTable.ext.buttons.pdfHtml5.action.call(this, e, dt, button, config);
                        datatable_sum(dt, false);
                    },
                    footer: true
                },
                {
                    extend: 'csv',
                    text: '{{ trans('file.CSV') }}',
                    exportOptions: {
                        columns: ':visible:Not(.not-exported)',
                        rows: ':visible'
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
                        columns: ':visible:Not(.not-exported)',
                        rows: ':visible'
                    },
                    action: function(e, dt, button, config) {
                        datatable_sum(dt, true);
                        $.fn.dataTable.ext.buttons.print.action.call(this, e, dt, button, config);
                        datatable_sum(dt, false);
                    },
                    footer: true
                },
                {
                    text: '{{ trans('file.delete') }}',
                    className: 'buttons-delete',
                    action: function(e, dt, node, config) {
                        return_id.length = 0;
                        $(':checkbox:checked').each(function(i) {
                            if (i) {
                                var returns = $(this).closest('tr').data('return');
                                return_id[i - 1] = returns[13];
                            }
                        });
                        if (return_id.length && confirm("Are you sure want to delete?")) {
                            $.ajax({
                                type: 'POST',
                                url: 'return-sale/deletebyselection',
                                data: {
                                    returnIdArray: return_id
                                },
                                success: function(data) {
                                    swal("Mensaje", data, "info");
                                }
                            });
                            dt.rows({
                                page: 'current',
                                selected: true
                            }).remove().draw(false);
                        } else if (!return_id.length)
                            swal("Error", "Ninguna Fila seleccionado!", "error");
                    }
                },
                {
                    extend: 'colvis',
                    text: '{{ trans('file.Column visibility') }}',
                    columns: ':gt(0)'
                },
            ],
            drawCallback: function() {
                var api = this.api();
                datatable_sum(api, false);
            }
        });


        function datatable_sum(dt_selector, is_calling_first) {
            var colIdx = 6;
            var total = 0;
            if (dt_selector.rows('.selected').any() && is_calling_first) {
                var rows = dt_selector.rows('.selected').indexes();
                dt_selector.cells(rows, colIdx, { page: 'current' }).data().each(function(val) {
                    var num = typeof val === 'string' ? parseFloat(val.replace(/[^\d.-]/g, '')) : (typeof val === 'number' ? val : 0);
                    if (!isNaN(num)) total += num;
                });
            } else {
                dt_selector.column(colIdx, { page: 'current' }).data().each(function(val) {
                    var num = typeof val === 'string' ? parseFloat(val.replace(/[^\d.-]/g, '')) : (typeof val === 'number' ? val : 0);
                    if (!isNaN(num)) total += num;
                });
            }
            $(dt_selector.column(colIdx).footer()).html(total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        }

        function returnDetails(returns) {
            $('input[name="return_id"]').val(returns[13]);
            var htmltext = '<strong>{{ trans('file.Date') }}: </strong>' + returns[0] +
                '<br><strong>{{ trans('file.reference') }}: </strong>' + returns[1] +
                '<br><strong>{{ trans('file.Warehouse') }}: </strong>' + returns[2] +
                '<br><br><div class="row"><div class="col-md-6"><strong>{{ trans('file.From') }}:</strong><br>' + returns[
                    3] + '<br>' + returns[4] + '<br>' + returns[5] + '<br>' + returns[6] + '<br>' + returns[7] + '<br>' +
                returns[8] +
                '</div><div class="col-md-6"><div class="float-right"><strong>{{ trans('file.To') }}:</strong><br>' +
                returns[9] + '<br>' + returns[10] + '<br>' + returns[11] + '<br>' + returns[12] + '</div></div></div>';
            $.get('return-sale/product_return/' + returns[13], function(data) {
                $(".product-return-list tbody").remove();
                var name_code = data[0];
                var qty = data[1];
                var unit_code = data[2];
                var tax = data[3];
                var tax_rate = data[4];
                var discount = data[5];
                var subtotal = data[6];
                var newBody = $("<tbody>");
                $.each(name_code, function(index) {
                    var newRow = $("<tr>");
                    var cols = '';
                    cols += '<td><strong>' + (index + 1) + '</strong></td>';
                    cols += '<td>' + name_code[index] + '</td>';
                    cols += '<td>' + qty[index] + ' ' + unit_code[index] + '</td>';
                    cols += '<td>' + (subtotal[index] / qty[index]) + '</td>';
                    cols += '<td>' + tax[index] + '(' + tax_rate[index] + '%)' + '</td>';
                    cols += '<td>' + discount[index] + '</td>';
                    cols += '<td>' + subtotal[index] + '</td>';
                    newRow.append(cols);
                    newBody.append(newRow);
                });

                var newRow = $("<tr>");
                cols = '';
                cols += '<td colspan=4><strong>{{ trans('file.Total') }}:</strong></td>';
                cols += '<td>' + returns[14] + '</td>';
                cols += '<td>' + returns[15] + '</td>';
                cols += '<td>' + returns[16] + '</td>';
                newRow.append(cols);
                newBody.append(newRow);

                var newRow = $("<tr>");
                cols = '';
                cols += '<td colspan=6><strong>{{ trans('file.Order Tax') }}:</strong></td>';
                cols += '<td>' + returns[17] + '(' + returns[18] + '%)' + '</td>';
                newRow.append(cols);
                newBody.append(newRow);

                var newRow = $("<tr>");
                cols = '';
                cols += '<td colspan=6><strong>{{ trans('file.grand total') }}:</strong></td>';
                cols += '<td>' + returns[19] + '</td>';
                newRow.append(cols);
                newBody.append(newRow);

                $("table.product-return-list").append(newBody);
            });
            var htmlfooter = '<p><strong>{{ trans('file.Return Note') }}:</strong> ' + returns[20] +
                '</p><p><strong>{{ trans('file.Staff Note') }}:</strong> ' + returns[21] +
                '</p><strong>{{ trans('file.Created By') }}:</strong><br>' + returns[22] + '<br>' + returns[23];
            $('#return-content').html(htmltext);
            $('#return-footer').html(htmlfooter);
            $('#return-details').modal('show');
        }

        if (all_permission.indexOf("returns-delete") == -1)
            $('.buttons-delete').addClass('d-none');


        // Cuando se seleccione una sucursal, mostrar sus puntos de ventas respectivos.
        $('#sucursal').on('change', function() {
            var id = $(this).val();
            var url = '{{ route('return-sale.getPuntosVenta', ':id') }}';
            url = url.replace(':id', id);

            $("select[name='codigo_punto_venta']").empty();

            $.ajax({
                url: url,
                type: "GET",
                success: function(data) {
                    console.log('Puntos de venta:', data);
                    for (let i = 0; i < data.length; i++) {
                        $("select[name='codigo_punto_venta']").append('<option value="' + data[i]
                            .codigo_punto_venta + '">' + data[i].codigo_punto_venta + ' - ' + data[
                                i].nombre_punto_venta + '</option>');
                    }
                    $('.selectpicker').selectpicker('refresh');
                },
                error: function(xhr, status, error) {
                    console.error('Error al cargar puntos de venta:', xhr.status, xhr.responseText);
                }
            });
        })

        $('#facturas_modal').DataTable({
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
            'lengthMenu': [
                [5, 10, 50, -1],
                [5, 10, 50, "All"]
            ]
        });


        function modalBuscar() {
            $('#searchFacturas').modal({
                backdrop: 'static',
                keyboard: false
            });
            loadPuntoVenta();
            $('#searchFacturas').modal('show');
        }



        function filtrarFacturas() {
            var start_date_get = $("#fecha_inicio").val();
            var end_date_get = $("#fecha_fin").val();
            var puntoVenta = $("select[name='codigo_punto_venta']").val();
            console.log(start_date_get + " | " + end_date_get + " | " + puntoVenta);
            if (puntoVenta == "") {
                swal("Mensaje", "Seleccione un Punto de Venta", "info");
                return;
            }
            $('#facturas_modal').DataTable({
                destroy: true,
                "processing": true,
                "serverSide": true,
                "ajax": {
                    url: "return-sale/list_invoice",
                    dataType: "json",
                    data: {
                        fechaInc: start_date_get,
                        fechaFin: end_date_get,
                        documentoSector: $("select[name='documentoSector']").val(),
                        opcion: $("select[name='buscarFiltro']").val(),
                        sucursal: $("select[name='sucursal']").val(),
                        puntoVenta: $("select[name='codigo_punto_venta']").val(),
                        valor: $("#textoBuscar").val()
                    },
                    type: "post"
                },
                "createdRow": function(row, data, dataIndex) {
                    $(row).addClass('invoice-link');
                    //$(row).attr('data-presale', data['id']);
                },
                "columns": [{
                        "data": "numeroFactura"
                    },
                    {
                        "data": "documentoSector"
                    },
                    {
                        "data": "numeroDocumento"
                    },
                    {
                        "data": "nombreRazonSocial"
                    },
                    {
                        "data": "montoTotalMoneda"
                    },
                    {
                        "data": "fechaEmision"
                    },
                    {
                        "data": "options"
                    },
                ],
                'columnDefs': [{
                    "orderable": true,
                    'targets': [0, 1, 2, 4, 5]
                }],
                'language': {

                    'lengthMenu': '_MENU_ {{ trans('file.records per page') }}',
                    "info": '<small>{{ trans('file.Showing') }} _START_ - _END_ (_TOTAL_)</small>',
                    "search": '{{ trans('file.Search') }}',
                    'paginate': {
                        'previous': '<i class="dripicons-chevron-left"></i>',
                        'next': '<i class="dripicons-chevron-right"></i>'
                    }
                },
                order: [
                    ['0', 'desc']
                ],
                'lengthMenu': [
                    [5, 10, 50, -1],
                    [5, 10, 50, "All"]
                ]
            });
        }


        $(document).on("click", "table.return-list tbody .imprimir-factura-modal", function(event) {
            var id = $(this).data('id').toString();
            var url = '{{ route('return.obtener_bytes_factura', ':id') }}';
            url = url.replace(':id', id);
            $.ajax({
                url: url,
                type: "GET",
                dataType: "json",
                async: false,
                success: function(data) {
                    console.log(data);
                    $('#pdfID').attr('src', 'data:application/pdf;base64,' + data['bytes']);
                    console.log('data:application/pdf;base64,' + data['bytes']);
                    $('#imprimir-factura-modal').modal('show');
                },
                error: function(XMLHttpRequest, textStatus, errorThrown) {
                    swal("Error",
                        "Ocurrio un error del servidor, intente de nuevo ó contacte a soporte",
                        "error");
                }
            });
        });

        $(document).on("click", "table.return-list tbody .consultar-estado-nota-btn", function(event) {
            var $btn = $(this);
            var returnId = $btn.data('id');
            var cuf = String($btn.data('cuf') || '').trim();
            var puntoVenta = $btn.data('ptoventa');
            var sucursal = $btn.data('sucursal');

            $('#siat-nota-nro').text($btn.data('nro-nota') || '-');
            $('#siat-nota-ref').text($btn.data('reference') || '-');
            $('#siat-nota-venta-ref').text($btn.data('venta-ref') || '-');
            $('#siat-nota-cliente').text($btn.data('cliente') || '-');
            $('#siat-nota-nit').text($btn.data('nit') || '-');
            $('#siat-nota-fecha').text($btn.data('fecha') || '-');
            $('#siat-nota-total').text('Bs. ' + ($btn.data('total') || '0.00'));
            $('#siat-nota-estado-val').text('-');
            $('#siat-nota-cuf').text(cuf || '-');
            $('#siat-nota-codigo').text('-');
            $('#siat-nota-descripcion').text('-');
            $('#siat-nota-transaccion').text('-');
            $('#siat-nota-recepcion').text('-');
            $('#siat-nota-badge').attr('class', 'badge badge-secondary').text('Consultando...');
            $('#siat-nota-url-qr').attr('href', '#').hide();
            $('#siat-nota-mensajes-wrap').hide();
            $('#siat-nota-mensajes').empty();

            $.ajax({
                url: "{{ route('return-sale.estado-nota-siat') }}",
                type: "POST",
                data: {
                    return_id: returnId,
                    cuf: cuf,
                    punto_venta_id: puntoVenta,
                    sucursal_id: sucursal
                },
                success: function(data) {
                    if (!data || !data.estado) {
                        swal('Mensaje Error', (data && data.mensaje) ? data.mensaje : 'No se pudo consultar el estado en SIAT.', 'error');
                        return;
                    }

                    var codigoEstado = data.codigo_estado !== null && data.codigo_estado !== undefined ? String(data.codigo_estado) : '-';
                    var desc = String(data.codigo_descripcion || '-');
                    var descUpper = desc.toUpperCase();
                    var badgeClass = 'badge badge-info';
                    if (codigoEstado === '690' || descUpper === 'VALIDA') {
                        badgeClass = 'badge badge-success';
                    } else if (codigoEstado === '691' || descUpper === 'ANULADA' || descUpper.indexOf('RECHAZ') !== -1) {
                        badgeClass = 'badge badge-danger';
                    } else if (descUpper.indexOf('OBSERV') !== -1 || descUpper.indexOf('PEND') !== -1) {
                        badgeClass = 'badge badge-warning';
                    }

                    $('#siat-nota-badge').attr('class', badgeClass).text(codigoEstado + ' - ' + desc);
                    $('#siat-nota-estado-val').text(desc);
                    $('#siat-nota-codigo').text(codigoEstado);
                    $('#siat-nota-descripcion').text(desc);
                    $('#siat-nota-transaccion').text(data.istransaccion ? 'Exitosa (true)' : 'No confirmada (false)');
                    $('#siat-nota-recepcion').text(data.codigo_recepcion || '-');

                    if (data.url_siat) {
                        $('#siat-nota-url-qr').attr('href', data.url_siat).show();
                    }

                    if (Array.isArray(data.mensajes_recepcion) && data.mensajes_recepcion.length > 0) {
                        data.mensajes_recepcion.forEach(function(m) {
                            var txt = typeof m === 'object' && m !== null
                                ? ((m.codigo ? '[' + m.codigo + '] ' : '') + (m.descripcion || JSON.stringify(m)))
                                : String(m);
                            $('#siat-nota-mensajes').append($('<li>').text(txt));
                        });
                        $('#siat-nota-mensajes-wrap').show();
                    }

                    $('#estado-nota-siat-modal').modal('show');
                },
                error: function(request) {
                    swal("Error", "Error al consultar el estado en SIAT: " + request.responseText, "error");
                }
            });
        });

        $(document).on("click", "table.return-list tbody .anula-factura-modal", function(event) {
            var $btn = $(this);
            var id = $btn.data('id').toString();
            $('input[name="return_anula_id"]').val(id);
            $('#modal-ret-nro-nota').text($btn.data('nro-nota') || '-');
            $('#modal-ret-reference').text($btn.data('reference') || '-');
            $('#modal-ret-venta-ref').text($btn.data('venta-ref') || '-');
            $('#modal-ret-cliente').text($btn.data('cliente') || '-');
            $('#modal-ret-nit').text($btn.data('nit') || '-');
            $('#modal-ret-fecha').text($btn.data('fecha') || '-');
            $('#modal-ret-total').text('Bs. ' + ($btn.data('total') || '0.00'));
            $('#modal-ret-correo').text($btn.data('correo') || 'Sin correo registrado');
            $('#modal-ret-cuf-nota').text($btn.data('cuf-nota') || '-');
            $('#anula-factura-modal').modal('show');
        });

        $(document).on("click", "#btn_submit", function(event) {
            var id = $('input[name="return_anula_id"]').val();
            var id_motivo = $('select[name="motivo"]').val();
            if (id_motivo == null || id_motivo == '') {
                swal("Error", "Seleccione motivo antes de confirmar!", "error");
                return;
            }
            $.ajax({
                url: "return-sale/anula_nota/" + id + "/" + id_motivo,
                type: "GET",
                dataType: "json",
                async: false,
                success: function(data) {
                    console.log(data);
                    if (data.status) {
                        swal("Mensaje", data.mensaje, "success");
                        location.reload();
                    } else
                        swal("Error", "Error: " + data.mensaje, "error");
                },
                error: function(XMLHttpRequest, textStatus, errorThrown) {
                    swal("Error",
                        "Ocurrio un error del servidor, intente de nuevo ó contacte a soporte \n" +
                        "error: " + errorThrown,
                        "error");
                }
            });
        });
    </script>
@endsection('content')
