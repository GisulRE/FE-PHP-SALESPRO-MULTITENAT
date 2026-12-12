<?php

namespace App\Http\Controllers;

use App\Account;
use App\AccountPayment;
use App\Biller;
use App\Biller_Warehouses;
use App\Brand;
use App\Cashier;
use App\Category;
use App\ControlContingencia;
use App\Coupon;
use App\CredencialCafc;
use App\Customer;
use App\CustomerGroup;
use App\CustomerNit;
use App\CustomerSale;
use App\Delivery;
use App\Employee;
use App\GeneralSetting;
use App\GiftCard;
use App\Http\Traits\SiatTrait;
use App\Http\Traits\CufdTrait;
use App\LoteSale;
use App\MethodPayment;
use App\Payment;
use App\PaymentWithCheque;
use App\PaymentWithCreditCard;
use App\PaymentWithGiftCard;
use App\PaymentWithPaypal;
use App\PosSetting;
use App\PreSale;
use App\Quotation;
use App\PrinterConfig;
use App\Product;
use App\Product_Sale;
use App\Product_Warehouse;
use App\ProductAssociated;
use App\ProductLote;
use App\ProductPurchase;
use App\ProductVariant;
use App\Sale;
use App\SiatCufd;
use App\SiatParametricaVario;
use App\SiatPuntoVenta;
use App\SiatSucursal;
use App\Tax;
use App\Tip;
use App\Unit;
use App\User;
use App\UserCategory;
use App\Variant;
use App\Warehouse;
use Auth;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use DB;
use Error;
use Exception;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB as FacadesDB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NumberToWords\NumberToWords;
use Spatie\Permission\Models\Role;
use Stripe\Stripe;

use App\Helpers\WhatsAppHelper;

class SaleController extends Controller
{
    use SiatTrait, CufdTrait;

    protected static $taxesCache = null;
    protected static $unitsCache = null;

    private function writePosSiatDebug(string $event, array $context = []): void
    {
        try {
            $line = sprintf(
                "[%s] %s %s%s",
                date('Y-m-d H:i:s'),
                $event,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                PHP_EOL
            );
            file_put_contents(storage_path('logs/pos_siat_debug.log'), $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // No interrumpir el flujo de venta si el log auxiliar falla.
        }
    }

    private function resolveSucursalCode($value): ?int
    {
        if ($value === null || $value === '' || $value === 'null' || $value === 'undefined') {
            return null;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        $textValue = trim((string) $value);
        if ($textValue === '' || $textValue === 'null' || $textValue === 'undefined') {
            return null;
        }

        if (strpos($textValue, '|') !== false) {
            $textValue = trim(explode('|', $textValue)[0]);
        }

        if (is_numeric($textValue)) {
            return (int) $textValue;
        }

        $upperValue = strtoupper($textValue);

        $sucursal = SiatSucursal::whereRaw('UPPER(nombre) = ?', [$upperValue])
            ->orWhereRaw('UPPER(descripcion_sucursal) = ?', [$upperValue])
            ->orWhereRaw('UPPER(domicilio_tributario) = ?', [$upperValue])
            ->first();

        return $sucursal ? (int) $sucursal->sucursal : null;
    }

    public function index()
    {
        @ini_set('memory_limit', '512M');
        $start_date = date('Y-m-d', strtotime(' -7 day'));
        $end_date = date('Y-m-d');

        try {
            $user = Auth::user();
            $role = $user ? Role::find($user->role_id) : null;
            $is_admin = $user && ($user->role_id <= 2 || ($role && in_array(strtolower($role->name ?? ''), ['admin', 'superadmin', 'administrador', 'owner'])));
            $has_permission = $is_admin || ($role && method_exists($role, 'hasPermissionTo') && $role->hasPermissionTo('sales-index'));

            if ($has_permission) {
                $all_permission = [];
                if ($user && $user->role_id) {
                    $all_permission = \DB::table('permissions')
                        ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                        ->where('role_id', $user->role_id)
                        ->pluck('name')
                        ->toArray();
                }

                if (empty($all_permission)) {
                    $all_permission = ['sales-index', 'sales-add'];
                }

                $lims_gift_card_list = GiftCard::where("is_active", true)->get();
                $lims_pos_setting_data = PosSetting::latest()->first();
                $lims_account_list = Account::where('is_active', true)->get();
                $lims_methodpay_list = MethodPayment::where('name', '!=', 'Guardar Mas Tarde')->get();
                $lista_documentos = SiatParametricaVario::where('tipo_clasificador', 'tipoDocumentoIdentidad')->get();

                return view('sale.index', compact('lims_gift_card_list', 'lims_pos_setting_data', 'lims_account_list', 'all_permission', 'start_date', 'end_date', 'lims_methodpay_list', 'lista_documentos'));
            } else {
                return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error en SaleController@index: ' . $e->getMessage());
            $all_permission = ['sales-index', 'sales-add'];
            $lims_gift_card_list = collect();
            $lims_pos_setting_data = PosSetting::latest()->first();
            $lims_account_list = collect();
            $lims_methodpay_list = collect();
            $lista_documentos = collect();
            return view('sale.index', compact('lims_gift_card_list', 'lims_pos_setting_data', 'lims_account_list', 'all_permission', 'start_date', 'end_date', 'lims_methodpay_list', 'lista_documentos'));
        }
    }

    public function saleData(Request $request)
    {
        ini_set('memory_limit', '512M');
        try {
            $start_date = $request->input('start_date');
        $end_date = $request->input('end_date');

        if (empty($start_date) || $start_date === 'undefined' || $start_date === 'null') {
            $start_date = date('Y-m-d', strtotime('-30 day'));
        }
        if (empty($end_date) || $end_date === 'undefined' || $end_date === 'null') {
            $end_date = date('Y-m-d');
        }
        $end_date_full = $end_date . " 23:59:59";

        $req_permissions = is_array($request->input('all_permission')) 
            ? $request->input('all_permission') 
            : (is_array(session('permissions')) ? session('permissions') : ['sales-index', 'sales-add', 'sales-edit', 'sales-delete']);

        $columns = array(
            1 => 'created_at',
            2 => 'reference_no',
            7 => 'grand_total',
            8 => 'paid_amount',
        );

        $user = Auth::user();
        $role = ($user && $user->role_id) ? Role::find($user->role_id) : null;
        $is_admin = $user && ($user->role_id <= 2 || ($role && in_array(strtolower($role->name ?? ''), ['admin', 'superadmin', 'administrador', 'propietario', 'owner'])));
        $has_all_permission = $is_admin
            || (is_array(session('permissions')) && in_array('sales-index-all', session('permissions')))
            || ($role && method_exists($role, 'hasPermissionTo') && $role->hasPermissionTo('sales-index-all'));

        $baseQuery = Sale::query();
        if (!$has_all_permission && Auth::check()) {
            $baseQuery->where('sales.user_id', Auth::id());
        }

        if ($start_date !== '2000-01-01' && $start_date !== '1970-01-01') {
            $baseQuery->where('sales.created_at', '>=', $start_date . ' 00:00:00')
                      ->where('sales.created_at', '<=', $end_date_full);
        }

        $totalData = (clone $baseQuery)->count();

        $totalFiltered = $totalData;
        $req_length = $request->input('length');
        if ($req_length && $req_length != -1) {
            $limit = (int)$req_length;
        } else if ($req_length == -1) {
            $limit = 500;
        } else {
            $limit = 10;
        }

        $start = $request->input('start', 0);
        $order = 'sales.' . ($columns[$request->input('order.0.column')] ?? 'created_at');
        $dir = $request->input('order.0.dir', 'desc');

        $eagerRelations = ['biller', 'customer', 'warehouse', 'user', 'customerSale', 'payments', 'coupon', 'productSales.employee'];

        if (empty($request->input('search.value'))) {
            $sales = (clone $baseQuery)
                ->with($eagerRelations)
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        } else {
            $search = $request->input('search.value');
            $cleanSearch = str_replace(',', '', $search);

            $q = (clone $baseQuery)
                ->select('sales.*')
                ->with($eagerRelations)
                ->leftJoin('customers', 'sales.customer_id', '=', 'customers.id')
                ->leftJoin('billers', 'sales.biller_id', '=', 'billers.id');

            $castExpr = \DB::getDriverName() === 'pgsql' ? 'CAST((sales.grand_total - sales.paid_amount) AS TEXT)' : '(sales.grand_total - sales.paid_amount)';
            $q->where(function($query) use ($search, $cleanSearch, $castExpr) {
                $query->whereDate('sales.date_sell', '=', date('Y-m-d', strtotime(str_replace('/', '-', $search))))
                      ->orWhere('sales.reference_no', 'LIKE', "%{$search}%")
                      ->orWhere('customers.name', 'LIKE', "%{$search}%")
                      ->orWhere('billers.name', 'LIKE', "%{$search}%")
                      ->orWhere('sales.grand_total', 'LIKE', "%{$cleanSearch}%")
                      ->orWhere('sales.paid_amount', 'LIKE', "%{$cleanSearch}%")
                      ->orWhereRaw("{$castExpr} LIKE ?", ["%{$cleanSearch}%"]);
            });

            $totalFiltered = $q->count();

            $sales = $q->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        }
        $data = array();
        $isAdminUser = $this->isAdminUser(Auth::user());
        if (!empty($sales)) {
            foreach ($sales as $key => $sale) {
                $nestedData['id'] = $sale->id;
                $nestedData['key'] = $key;
                $nestedData['date'] = date(config('date_format'), strtotime($sale->date_sell));
                $nestedData['reference_no'] = $sale->reference_no . $this->getEstadoVentaFacturadaObject($sale->customerSale);
                
                $employes_names = "";
                if (!empty($sale->productSales)) {
                    foreach ($sale->productSales as $sale_data) {
                        if ($sale_data->employee) {
                            $employes_names .= " " . $sale_data->employee->name;
                        }
                    }
                }
                
                // Validar biller
                if ($sale->biller) {
                    $nestedData['biller'] = '<div>' . $sale->biller->name . '</div><div>' . $employes_names . '</div>';
                } else {
                    $nestedData['biller'] = '<div>N/A</div><div>' . $employes_names . '</div>';
                }
                
                // Validar customer
                if ($sale->customer) {
                    if (!empty($sale->codigoCliente))
                        $nestedData['customer'] = $sale->customer->name . "|" . $sale->codigoCliente . "|" . ($sale->numero_medidor ?? '');
                    else
                        $nestedData['customer'] = $sale->customer->name;
                } else {
                    $nestedData['customer'] = "Sin Nombre Cliente";
                }

                if ($sale->sale_status == 1) {
                    $nestedData['sale_status'] = '<span class="badge badge-success">' . trans('file.Completed') . '</span>';
                    $sale_status = trans('file.Completed');
                } elseif ($sale->sale_status == 2) {
                    $nestedData['sale_status'] = '<span class="badge badge-danger">' . trans('file.Pending') . '</span>';
                    $sale_status = trans('file.Pending');
                } elseif ($sale->sale_status == 4) {
                    $nestedData['sale_status'] = '<span class="badge badge-info">' . trans('file.Receivable') . '</span>';
                    $sale_status = trans('file.Receivable');
                } else {
                    $nestedData['sale_status'] = '<span class="badge badge-warning">' . trans('file.Draft') . '</span>';
                    $sale_status = trans('file.Draft');
                }

                if ($sale->payment_status == 1) {
                    $nestedData['payment_status'] = '<span class="badge badge-danger">' . trans('file.Pending') . '</span>';
                } elseif ($sale->payment_status == 2) {
                    $nestedData['payment_status'] = '<span class="badge badge-danger">' . trans('file.Due') . '</span>';
                } elseif ($sale->payment_status == 3) {
                    $nestedData['payment_status'] = '<span class="badge badge-warning">' . trans('file.Partial') . '</span>';
                } else {
                    $nestedData['payment_status'] = '<span class="badge badge-success">' . trans('file.Paid') . '</span>';
                }

                $nestedData['grand_total'] = number_format((float)($sale->grand_total ?? 0), 2);
                $nestedData['paid_amount'] = number_format((float)($sale->paid_amount ?? 0), 2);
                $nestedData['due'] = number_format((float)(($sale->grand_total ?? 0) - ($sale->paid_amount ?? 0)), 2);
                
                $payments_list = $sale->payments ?? [];
                $method = "";
                foreach ($payments_list as $payment) {
                    if ($payment->paying_method == "Efectivo") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-money' aria-hidden='true' title='Efectivo'></i> ";
                    }
                    if ($payment->paying_method == "Tarjeta_Credito_Debito") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-credit-card' aria-hidden='true' title='Tarjeta Debito/Credito'></i> ";
                    }
                    if ($payment->paying_method == "Qr_Simple" || $payment->paying_method == "Qr_simple") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-qrcode' aria-hidden='true' title='QR'></i> ";
                    }
                    if ($payment->paying_method == "Cheque") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-ticket' aria-hidden='true' title='Cheque'></i> ";
                    }
                    if ($payment->paying_method == "Deposito") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-university' aria-hidden='true' title='Deposito'></i> ";
                    }
                    if ($payment->paying_method == "Tarjeta_Regalo") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-gift' aria-hidden='true' title='Tarjeta de Regalo'></i> ";
                    }
                    if ($payment->paying_method == "Vale") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-address-card-o' aria-hidden='true' title='Vale'></i> ";
                    }
                    if ($payment->paying_method == "Otros") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-address-card' aria-hidden='true' title='Otros'></i> ";
                    }
                    if ($payment->paying_method == "Pago_Posterior") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-ravelry' aria-hidden='true' title='Pago_Posterior'></i> ";
                    }
                    if ($payment->paying_method == "Transferencia_Bancaria") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-superpowers' aria-hidden='true' title='Transferencia_Bancaria'></i> ";
                    }
                    if ($payment->paying_method == "Swift") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-meetup' aria-hidden='true' title='Swift'></i> ";
                    }
                    if ($payment->paying_method == "Canal_Pago") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-university' aria-hidden='true' title='Canal_Pago'></i> ";
                    }
                    if ($payment->paying_method == "Billetera_Movil") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-university' aria-hidden='true' title='Billetera_Movil'></i> ";
                    }
                    if ($payment->paying_method == "Pago_Online") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-university' aria-hidden='true' title='Pago_Online'></i> ";
                    }
                    if ($payment->paying_method == "Debito_Automatico") {
                        $method = $method . "<i style='font-size: x-large;' class='fa fa-university' aria-hidden='true' title='Debito_Automatico'></i> ";
                    }
                }
                if ($method == "") {
                    $nestedData['paymethod'] = "Sin Pagar";
                } else {
                    $nestedData['paymethod'] = $method;
                }

                //////////////////////////////////////////////////////////////////////////
                //////////////////////////////////////
                // Se insertará botón para AnularFactura solo a casos que la venta esté facturada.

                $venta_facturada = CustomerSale::where('sale_id', $sale->id)->first(['estado_factura', 'cuf', 'nro_factura']);
                
                $nestedData['options'] = '<div class="btn-group">
                            <button type="button" class="btn btn-default btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">' . trans("file.action") . '
                            <span class="caret"></span>
                            <span class="sr-only">Toggle Dropdown</span>
                            </button>
                            <ul class="dropdown-menu edit-options dropdown-menu-right dropdown-default" user="menu">
                                <li>
                                    <button type="button" class="btn btn-link print-sale-modal" data-url="' . route('sale.invoice.preview', $sale->id) . '"><i class="fa fa-copy"></i> ' . trans('file.Print Sale') . '</button>
                                </li>
                                <li>
                                    <button type="button" class="btn btn-link view"><i class="fa fa-eye"></i> ' . trans('file.View') . '</button>
                                </li>';
                if (in_array("sales-edit", $req_permissions) && $venta_facturada == null) {
                    if ($sale->sale_status != 3) {
                        $nestedData['options'] .= '<li>
                            <a href="' . route('sales.edit', $sale->id) . '" class="btn btn-link"><i class="dripicons-document-edit"></i> ' . trans('file.edit') . '</a>
                            </li>';
                    } else {
                        $nestedData['options'] .= '<li>
                            <a href="' . url('sales/' . $sale->id . '/create') . '" class="btn btn-link"><i class="dripicons-document-edit"></i> ' . trans('file.edit') . '</a>
                        </li>';
                    }
                }

                if ($sale->sale_status == 4) {
                    $nestedData['options'] .=
                        '<li>
                        <button type="button" class="get-payment btn btn-link" data-id = "' . $sale->id . '"><i class="fa fa-money"></i> ' . trans('file.View Payment') . '</button>
                    </li>
                    <li>
                        <button type="button" class="add-delivery btn btn-link" data-id = "' . $sale->id . '"><i class="fa fa-truck"></i> ' . trans('file.Add Delivery') . '</button>
                    </li>';
                } else {
                    $nestedData['options'] .=
                        '<li>
                        <button type="button" class="add-payment btn btn-link" data-id = "' . $sale->id . '" data-toggle="modal" data-target="#add-payment"><i class="fa fa-plus"></i> ' . trans('file.Add Payment') . '</button>
                    </li>
                    <li>
                        <button type="button" class="get-payment btn btn-link" data-id = "' . $sale->id . '"><i class="fa fa-money"></i> ' . trans('file.View Payment') . '</button>
                    </li>
                    <li>
                        <button type="button" class="add-delivery btn btn-link" data-id = "' . $sale->id . '"><i class="fa fa-truck"></i> ' . trans('file.Add Delivery') . '</button>
                    </li>';
                }

                if (!empty($venta_facturada)) {

                    if ($venta_facturada->estado_factura == 'ANULADO') {
                        // Factura anulada: ofrecer re-facturar
                        $nestedData['options'] .=
                            '<li>
                            <button type="button" class="refacturar-modal btn btn-link" data-id="' . $sale->id . '" data-customer-id="' . $sale->customer_id . '"><i class="fa fa-refresh"></i> Re-Facturar</button>
                        </li>';
                        if ($isAdminUser) {
                            $nestedData['options'] .=
                                '<li>
                                <button type="button" class="reenlazar-factura-modal btn btn-link text-info" data-id="' . $sale->id . '" data-ref="' . e($sale->reference_no) . '"><i class="fa fa-link"></i> Reenlazar Factura (Admin)</button>
                            </li>';
                        }
                    } else {
                        // Vigente, Contingencia, Masivo: mostrar botón imprimir (solo ver/imprimir existente)
                        $nestedData['options'] .=
                            '<li>
                            <button type="button" class="imprimir-factura-modal btn btn-link" data-id="' . $sale->id . '" data-url="' . url('sales/imprimir_factura/' . $sale->id) . '"><i class="fa fa-print"></i> ' . 'Imprimir Factura' . '</button>
                        </li>';
                    }

                    if (in_array("sales-delete", $req_permissions) && ($venta_facturada->estado_factura == 'VIGENTE' || $venta_facturada->estado_factura == 'FACTURADA')) {
                        // Vigente: mostrar botón anular
                        $nestedData['options'] .=
                            '<li>
                                <button type="button" class="anular-factura-modal btn btn-link" data-id="' . $sale->id . '" data-toggle="modal" data-target="#anular-factura-modal"><i class="fa fa-file-excel-o"></i> ' . __("file.Cancel Invoice") . '</button>
                            </li>';
                    }

                    if ($venta_facturada->estado_factura == 'VIGENTE' || $venta_facturada->estado_factura == 'FACTURADA') {
                        // Vigente: mostrar botón Emitir Nota Crédito/Débito
                        $nestedData['options'] .=
                            '<li>
                                <button type="button" class="emitir-nota-credito-debito-btn btn btn-link text-warning" data-id="' . $sale->id . '"><i class="fa fa-undo"></i> Emitir Nota Crédito/Débito</button>
                            </li>';
                    }

                    // Cerrar siempre el dropdown cuando existe registro de factura
                    $nestedData['options'] .= '
                            </ul>
                        </div>';
                } else {
                    // Venta sin factura (Nota de Venta): ofrecer opción para facturar
                    $nestedData['options'] .=
                        '<li>
                        <button type="button" class="facturar-venta-modal btn btn-link" data-id="' . $sale->id . '" data-customer-id="' . $sale->customer_id . '"><i class="fa fa-file-text-o"></i> ' . 'Facturar Venta' . '</button>
                    </li>';
                    if ($isAdminUser) {
                        $nestedData['options'] .=
                            '<li>
                            <button type="button" class="reenlazar-factura-modal btn btn-link text-info" data-id="' . $sale->id . '" data-ref="' . e($sale->reference_no) . '"><i class="fa fa-link"></i> Reenlazar Factura (Admin)</button>
                        </li>';
                    }

                    if (in_array("sales-delete", $req_permissions)) {
                        $nestedData['options'] .= '<form action="' . route('sales.destroy', $sale->id) . '" method="POST" style="display:inline">' . csrf_field() . method_field('DELETE') . '
                                    <li>
                                        <button type="submit" class="btn btn-link" onclick="return confirmDelete()"><i class="dripicons-trash"></i> ' . trans("file.delete") . '</button>
                                    </li></form>
                                </ul>
                            </div>';
                    } else {
                        $nestedData['options'] .= '</ul></div>';
                    }
                }
                //////////////////////////////////////
                //////////////////////////////////////////////////////////////////////////

                // data for sale details by one click
                $coupon_code = $sale->coupon ? $sale->coupon->code : null;

                // Validar relaciones
                $biller = $sale->biller;
                if (!$biller) {
                    $biller = new Biller();
                    $biller->name = 'N/A';
                    $biller->company_name = '';
                    $biller->email = '';
                    $biller->phone_number = '';
                    $biller->address = '';
                    $biller->city = '';
                }

                $customer = $sale->customer;
                if (!$customer) {
                    $customer = new Customer();
                    $customer->name = 'N/A';
                    $customer->phone_number = '';
                    $customer->address = '';
                    $customer->city = '';
                }

                $warehouse = $sale->warehouse;
                if (!$warehouse) {
                    $warehouse = new Warehouse();
                    $warehouse->name = 'N/A';
                }

                $nestedData['sale'] = array(
                    date(config('date_format'), strtotime($sale->date_sell)),
                    $sale->reference_no,
                    $sale_status,
                    $biller->name,
                    $biller->company_name ?? '',
                    $biller->email ?? '',
                    $biller->phone_number ?? '',
                    $biller->address ?? '',
                    $biller->city ?? '',
                    $customer->name,
                    $customer->phone_number ?? '',
                    $customer->address ?? '',
                    $customer->city ?? '',
                    $sale->id,
                    $sale->total_tax,
                    $sale->total_discount,
                    $sale->total_price,
                    $sale->order_tax,
                    $sale->order_tax_rate,
                    $sale->order_discount,
                    $sale->shipping_cost,
                    $sale->grand_total,
                    $sale->paid_amount,
                    $sale->sale_note ?? '',
                    $sale->staff_note ?? '',
                    $sale->user ? $sale->user->name : 'N/A',
                    $sale->user ? $sale->user->email : '',
                    $warehouse->name,
                    $coupon_code,
                    $sale->coupon_discount,
                    $sale->total_tips,
                    $venta_facturada ? ($venta_facturada->cuf ?? '') : '',
                    $venta_facturada ? ($venta_facturada->nro_factura ?? '') : ''
                );                
                $data[] = $nestedData;
            }
        }
        $json_data = array(
            "draw" => intval($request->input('draw')),
            "recordsTotal" => intval($totalData),
            "recordsFiltered" => intval($totalFiltered),
            "data" => $data,
            "start_date" => $start_date,
            "end_date" => $end_date,
        );

            return response()->json($json_data);
        } catch (\Throwable $e) {
            \Log::error('Error en saleData: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
            return response()->json([
                "draw" => intval($request->input('draw')),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => [],
                "error" => $e->getMessage()
            ]);
        }
    }

    public function create()
    {

        $user = Auth::user();
        $role = ($user && $user->role_id) ? Role::find($user->role_id) : null;
        $permissions = is_array(session('permissions')) ? session('permissions') : [];
        $is_admin = $user && ($user->role_id <= 2 || ($role && in_array(strtolower($role->name ?? ''), ['admin', 'superadmin', 'administrador', 'propietario', 'owner'])));
        $canAdd = $is_admin || in_array('sales-add', $permissions) || ($role && method_exists($role, 'hasPermissionTo') && $role->hasPermissionTo('sales-add'));

        if ($canAdd) {
            $all_permission = !empty($permissions) ? $permissions : ['sales-index', 'sales-add', 'sales-edit', 'sales-delete'];

            $lims_pos_setting_data = PosSetting::latest()->first();

            if ($user && $user->biller_id != null) {
                $biller_data = Biller::select('id', 'account_id', 'warehouse_id')->find($user->biller_id);
                $lims_account_data = $biller_data ? Account::select('id', 'name', 'account_no')->find($biller_data->account_id) : null;
            } else {
                $biller_data = $lims_pos_setting_data;
                $lims_account_data = Account::select('id', 'name', 'account_no')->where('is_default', true)->first();
            }

            $account_data = $lims_account_data ? ($lims_account_data->name . " [" . $lims_account_data->account_no . "]") : "Cuenta Principal";
            $accountId = $lims_account_data ? $lims_account_data->id : 0;
            $lims_cashier_data = Cashier::select('id', 'end_date')->where([['account_id', $accountId], ['is_active', true]])->first();
            $lims_customer_list = Customer::select('id', 'name', 'phone_number', 'is_credit', 'credit')->where('is_active', true)->get();
            $lims_customer_group_all = CustomerGroup::select('id', 'name')->where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::select('id', 'name')->where('is_active', true)->get();
            $lims_biller_list = Biller::select('id', 'name', 'company_name')->where('is_active', true)->get();
            $lims_tax_list = Tax::where('is_active', true)->get();
            $lims_methodpay_list = MethodPayment::select('id', 'name')->where('cbx', true)->get();
            $lims_product_list = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->where('type', '!=', 'insumo')->whereNull('is_variant')->get();
            foreach ($lims_product_list as $key => $product) {
                $images = explode(",", $product->image);
                $product->base_image = $images[0];
                if ($product->type == 'insumo') {
                    unset($lims_product_list[$key]);
                }
            }
            $lims_product_list_with_variant = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->whereNotNull('is_variant')->get();

            foreach ($lims_product_list_with_variant as $product) {
                $images = explode(",", $product->image);
                $product->base_image = $images[0];
                $lims_product_variant_data = $product->variant()->orderBy('position')->get();
                $main_name = $product->name;
                $temp_arr = [];
                foreach ($lims_product_variant_data as $key => $variant) {
                    $product->name = $main_name . ' [' . $variant->name . ']';
                    $product->code = $variant->pivot['item_code'];
                    $lims_product_list[] = clone ($product);
                }
            }

            $product_number = count($lims_product_list);
            $lims_brand_list = Brand::select('id', 'title', 'image')->where('is_active', true)->get();
            $lims_category_list = Category::select('id', 'name', 'image')->where('is_active', true)->get();

            if (Auth::user()->role_id > 2 && config('staff_access') == 'own') {
                $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')->where([
                    ['sale_status', 1],
                    ['user_id', Auth::id()],
                ])->orderBy('id', 'desc')->take(20)->get();
                $recent_draft = Sale::where([
                    ['sale_status', 3],
                    ['user_id', Auth::id()],
                ])->orderBy('id', 'desc')->take(20)->get();
            } else {
                $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')
                    ->where('sale_status', 1)->orderBy('id', 'desc')->take(20)->get();
                $recent_draft = Sale::where('sale_status', 3)->orderBy('id', 'desc')->take(20)->get();
            }
            $lims_coupon_list = Coupon::where('is_active', true)->get();
            $flag = 0;

            $lista_documentos = SiatParametricaVario::where('tipo_clasificador', 'tipoDocumentoIdentidad')->get();
            return view('sale.create', compact('all_permission', 'lims_customer_list', 'lims_customer_group_all', 'lims_warehouse_list', 'lims_product_list', 'product_number', 'lims_tax_list', 'lims_biller_list', 'lims_pos_setting_data', 'lims_brand_list', 'lims_category_list', 'recent_sale', 'recent_draft', 'lims_coupon_list', 'flag', 'lims_methodpay_list', 'biller_data', 'account_data', 'lista_documentos'));
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    private function getSiatMethodDescription(int $codigoMetodoPago): string
    {
        if ($codigoMetodoPago < 1) {
            return '';
        }
        $desc = SiatParametricaVario::where('tipo_clasificador', 'tipoMetodoPago')
            ->where('codigo_clasificador', $codigoMetodoPago)
            ->value('descripcion');
        return strtoupper(trim((string) $desc));
    }

    private function siatMethodIncludesGiftCard(int $codigoMetodoPago): bool
    {
        if ($codigoMetodoPago === 27) {
            return true;
        }
        return str_contains($this->getSiatMethodDescription($codigoMetodoPago), 'GIFT');
    }

    private function siatMethodIncludesCard(int $codigoMetodoPago): bool
    {
        if (in_array($codigoMetodoPago, [2, 4], true)) {
            return true;
        }
        $desc = preg_replace('/GIFT[\s-]*CARD/', '', $this->getSiatMethodDescription($codigoMetodoPago));
        return str_contains($desc, 'TARJETA') || str_contains($desc, 'CARD');
    }

    private function maskSiatCardNumber(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) ($raw ?? ''));
        $len = strlen($digits);
        if ($len < 13 || $len > 16) {
            return null;
        }
        return substr($digits, 0, 4) . str_repeat('0', $len - 8) . substr($digits, -4);
    }

    private function validateSiatPaymentConditions(array $data): ?string
    {
        $orderDiscount = (float) ($data['order_discount'] ?? 0);
        if ($orderDiscount < 0) {
            return 'El descuento adicional no puede ser negativo.';
        }
        $subtotals = array_map('floatval', (array) ($data['subtotal'] ?? []));
        $sumaSubtotales = array_sum($subtotals);
        if ($sumaSubtotales > 0 && $orderDiscount > ($sumaSubtotales + 0.001)) {
            return 'El descuento adicional no puede superar el subtotal de la venta.';
        }

        if (($data['bandera_factura_hidden'] ?? 0) != 1) {
            return null;
        }

        $metodoPago = (int) ($data['paid_by_id'] ?? 0);
        if ($metodoPago < 1) {
            return 'El código de método de pago SIAT es obligatorio.';
        }

        $grandTotal = (float) ($data['grand_total'] ?? 0);
        $sector = (int) ($data['bandera_codigo_documento_sector_hidden'] ?? $data['tipo_factura'] ?? 1);
        $includesGiftCard = $this->siatMethodIncludesGiftCard($metodoPago);
        $giftCardAmount = $includesGiftCard ? (float) ($data['monto_gift_card'] ?? $data['balance_gift_card'] ?? 0) : 0.0;

        if ($includesGiftCard) {
            if (in_array($sector, [2, 3, 13, 38, 40], true)) {
                return 'El pago con Gift Card no está habilitado para el documento sector seleccionado.';
            }
            if ($giftCardAmount <= 0) {
                return 'El monto de Gift Card debe ser mayor a 0.00 cuando el método de pago incluye Gift Card.';
            }
            if ($giftCardAmount > ($grandTotal + 0.001)) {
                return 'El monto de Gift Card no puede superar el monto total de la venta.';
            }
        }

        if ($grandTotal <= 0.0001) {
            return 'No se permite emitir facturas con monto total igual a 0.00.';
        }

        $montoSujetoIva = max(0, round($grandTotal - $giftCardAmount, 2));
        $isFullGiftCard = $includesGiftCard && abs($giftCardAmount - $grandTotal) < 0.001 && $giftCardAmount > 0;
        if ($montoSujetoIva <= 0.0001 && !$isFullGiftCard) {
            return 'No se permite emitir facturas con monto sujeto a IVA igual a 0.00, salvo cancelación íntegra con Gift Card.';
        }

        if ($this->siatMethodIncludesCard($metodoPago)) {
            $cardDigits = preg_replace('/\D/', '', (string) ($data['number_card'] ?? ''));
            if (strlen($cardDigits) < 13 || strlen($cardDigits) > 16) {
                return 'El número de tarjeta debe ser numérico y tener entre 13 y 16 dígitos.';
            }
        }

        $casoEspecial = (int) ($data['sales_caso_especial'] ?? $data['sales_caso_especial_hidden'] ?? 1);
        if ($casoEspecial !== 4) {
            $valDoc = trim((string) ($data['sales_valor_documento'] ?? ''));
            $razonSocial = trim((string) ($data['sales_razon_social'] ?? ''));
            if ($valDoc === '' || $razonSocial === '') {
                return 'Debe ingresar el NIT / CI y Razón Social válidos del cliente.';
            }
        }

        return null;
    }

    public function store(Request $request)
    {
        $is_ajax = $request->input('_ajax_flag') === '1';
        $rawDateSell = trim((string) $request->input('date_sell', ''));
        $now = Carbon::now();
        $dateSell = null;

        if ($rawDateSell !== '') {
            $dateOnlyPatterns = [
                '/^\d{2}-\d{2}-\d{4}$/',
                '/^\d{4}-\d{2}-\d{2}$/',
            ];
            $isDateOnly = false;
            foreach ($dateOnlyPatterns as $pattern) {
                if (preg_match($pattern, $rawDateSell)) {
                    $isDateOnly = true;
                    break;
                }
            }

            $formats = [
                'Y-m-d H:i:s',
                'Y-m-d H:i',
                'Y-m-d\TH:i',
                'd-m-Y H:i:s',
                'd-m-Y H:i',
                'd-m-Y',
                'Y-m-d',
            ];
            foreach ($formats as $format) {
                try {
                    $dateSell = Carbon::createFromFormat($format, $rawDateSell);
                    if ($dateSell !== false) {
                        break;
                    }
                } catch (\Throwable $e) {
                    $dateSell = null;
                }
            }

            if (!$dateSell) {
                $timestamp = strtotime($rawDateSell);
                if ($timestamp !== false) {
                    $dateSell = Carbon::createFromTimestamp($timestamp);
                }
            }

            if (!$dateSell) {
                $message = 'Fecha de venta invalida.';
                if ($is_ajax || $request->ajax() || $request->wantsJson() || $request->input('ajax_preview')) {
                    return response()->json(['status' => false, 'message' => $message], 422);
                }

                return redirect()->back()->with('not_permitted', $message);
            }

            if ($isDateOnly) {
                $dateSell->setTimeFrom($now);
            }
        } else {
            $dateSell = $now;
        }

        if ($dateSell->greaterThan($now)) {
            $message = 'La fecha de venta no puede ser futura.';
            if ($is_ajax || $request->ajax() || $request->wantsJson() || $request->input('ajax_preview')) {
                return response()->json(['status' => false, 'message' => $message], 422);
            }

            return redirect()->back()->with('not_permitted', $message);
        }

        $siatValidationError = $this->validateSiatPaymentConditions($request->all());
        if ($siatValidationError !== null) {
            if ($is_ajax || $request->ajax() || $request->wantsJson() || $request->input('ajax_preview')) {
                return response()->json(['status' => false, 'message' => $siatValidationError], 422);
            }

            return redirect()->back()->with('not_permitted', $siatValidationError);
        }

        try {
            \DB::beginTransaction();
            $data = $request->all();
            $data['user_id'] = Auth::id();
            $data['date_sell'] = $dateSell->format('Y-m-d H:i:s');
            $last_ref = Sale::select('reference_no')->orderBy('id', 'desc')->first();
            if ($last_ref != null && !empty($last_ref->reference_no)) {
                $nros = explode("-", $last_ref->reference_no);
                $nro = isset($nros[1]) ? (int) ltrim($nros[1], "0") : 0;
                $nro++;
                $nro = str_pad($nro, 8, "0", STR_PAD_LEFT);
            } else {
                $nro = str_pad(1, 8, "0", STR_PAD_LEFT);
            }

            if ($data['pos']) {
                $data['reference_no'] = 'NRV-' . $nro;
                $balance = $data['grand_total'] - $data['paid_amount'];

                if ($balance > 0 || $balance < 0) {
                    $data['payment_status'] = 2;
                } else {
                    $data['payment_status'] = 4;
                }

                if ($data['draft']) {
                    $lims_sale_data = Sale::find($data['sale_id']);
                    $lims_product_sale_data = Product_Sale::where('sale_id', $data['sale_id'])->get();
                    foreach ($lims_product_sale_data as $product_sale_data) {
                        $product_sale_data->delete();
                    }
                    $lims_sale_data->delete();
                }
            } else {
                $data['reference_no'] = 'NRV-' . $nro;
            }

            $document = $request->document;
            if ($document) {
                $v = Validator::make(
                    [
                        'extension' => strtolower($request->document->getClientOriginalExtension()),
                    ],
                    [
                        'extension' => 'in:jpg,jpeg,png,gif,pdf,csv,docx,xlsx,txt',
                    ]
                );
                if ($v->fails()) {
                    return redirect()->back()->withErrors($v->errors());
                }

                $documentName = $document->getClientOriginalName();
                $document->move('public/sale/documents', $documentName);
                $data['document'] = $documentName;
            }
            // verificar si tiene cupones
            if ($data['coupon_active']) {
                $lims_coupon_data = Coupon::find($data['coupon_id']);
                $lims_coupon_data->used += 1;
                $lims_coupon_data->save();
            }

            $selected_customer_id = isset($data['customer_id']) ? (int) $data['customer_id'] : 0;

            /** Get customer by document or else by id */
            if (isset($data['sales_valor_documento']) && $data['sales_valor_documento'] != null) {
                if ($selected_customer_id > 0) {
                    $lims_customer_data = Customer::find($selected_customer_id);
                    $data['customer_id'] = $selected_customer_id;
                } else {
                    $lims_customer_data = Customer::where([['valor_documento', $data['sales_valor_documento']], ['is_active', true]])->first();
                    if ($lims_customer_data) {
                        $data['customer_id'] = $lims_customer_data->id;
                    } else {
                        $lims_customer_data = Customer::find($data['customer_id']);
                    }
                }
            } else {
                $lims_customer_data = Customer::find($selected_customer_id ?: $data['customer_id']);
                if ($selected_customer_id > 0) {
                    $data['customer_id'] = $selected_customer_id;
                }
            }
            if (!$lims_customer_data) {
                $lims_customer_data = Customer::find($data['customer_id']);
            }

            // Normalizar/Redondear montos a 2 decimales antes de guardar la venta
            $round_keys = ['total_price', 'order_tax', 'order_discount', 'shipping_cost', 'grand_total', 'paid_amount'];
            foreach ($round_keys as $k) {
                if (isset($data[$k])) {
                    $data[$k] = number_format((float) $data[$k], 2, '.', '');
                }
            }

            // Extraer y limpiar campos auxiliares que no existen en la tabla sales
            $presale_id_val = isset($data['presale_id']) ? $data['presale_id'] : '0';
            unset($data['presale_id']);

            // Vincular con proforma si fue cargada desde el POS
            if (!empty($data['quotation_id_loaded']) && is_numeric($data['quotation_id_loaded']) && (int)$data['quotation_id_loaded'] > 0) {
                $data['quotation_id'] = (int)$data['quotation_id_loaded'];
            } else {
                $data['quotation_id'] = null;
            }
            // Validar que vengan productos
            if (empty($data['product_id']) || !is_array($data['product_id']) || count($data['product_id']) === 0) {
                $errorMsg = 'No hay productos agregados en la venta.';
                if ($is_ajax || $request->ajax() || $request->wantsJson()) {
                    return response()->json(['status' => false, 'message' => $errorMsg], 422);
                }
                return redirect()->back()->with('not_permitted', $errorMsg);
            }

            $data['item'] = count($data['product_id']);

            $lims_sale_data = Sale::create($data);


            //collecting mail data
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['reference_no'] = $lims_sale_data->reference_no;
            $mail_data['sale_status'] = $lims_sale_data->sale_status;
            $mail_data['payment_status'] = $lims_sale_data->payment_status;
            $mail_data['total_qty'] = $lims_sale_data->total_qty;
            $mail_data['total_price'] = $lims_sale_data->total_price;
            $mail_data['order_tax'] = $lims_sale_data->order_tax;
            $mail_data['order_tax_rate'] = $lims_sale_data->order_tax_rate;
            $mail_data['order_discount'] = $lims_sale_data->order_discount;
            $mail_data['shipping_cost'] = $lims_sale_data->shipping_cost;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_sale_data->paid_amount;

            $product_id = $data['product_id'];
            $product_code = $data['product_code'];
            $qty = $data['qty'];
            $sale_unit = $data['sale_unit'];
            $net_unit_price = $data['net_unit_price'];
            $discount = $data['discount'];
            $tax_rate = $data['tax_rate'];
            $tax = $data['tax'];
            $total = $data['subtotal'];
            $employee = $data['employee'];
            $presale = $data['presale'];
            $basicservice = $data['basicservice'];
            $product_description = $data['product_description'];
            $product_sale = [];

            $user = Auth::user();
            $stock_outsale = false;

            foreach ($product_id as $i => $id) {
                $lims_product_data = Product::find($id);
                $product_sale['variant_id'] = null;
                if (
                    ($lims_product_data->type == 'combo' || $lims_product_data->type == 'producto_terminado')
                    && ($data['sale_status'] == 1 || $data['sale_status'] == 4)
                ) {
                    $product_list = explode(",", $lims_product_data->product_list);
                    $qty_list = explode(",", $lims_product_data->qty_list);
                    $price_list = explode(",", $lims_product_data->price_list);
                    $cost_total = 0;
                    foreach ($product_list as $key => $child_id) {
                        $child_data = Product::find($child_id);
                        $cost_total += ($this->costoActualizadoProducto($child_data->id, null) * $qty_list[$key]);
                        if ($child_data->unit_id != 0 && $child_data->type != 'digital') {
                            $child_warehouse_data = Product_Warehouse::where([
                                ['product_id', $child_id],
                                ['warehouse_id', $data['warehouse_id']],
                            ])->first();
                            if ($child_warehouse_data && $child_warehouse_data->qty >= ($qty[$i] * $qty_list[$key])) {
                                $child_data->qty -= $qty[$i] * $qty_list[$key];
                                $child_warehouse_data->qty -= $qty[$i] * $qty_list[$key];
                                $qtytotal = $qty[$i] * $qty_list[$key];
                                $child_data->save();
                                $child_warehouse_data->save();
                                \DB::table('record')->insert([
                                    'transaction_id' => $lims_sale_data->id,
                                    'warehouse_id' => $data['warehouse_id'],
                                    'product_id' => $child_id,
                                    'reference_no' => $data['reference_no'],
                                    'transaction_type' => 1,
                                    'product_qty_before' => 0,
                                    'product_qty_after' => 0,
                                    'warehouse_qty_before' => $child_warehouse_data->qty + $qty[$i] * $qty_list[$key],
                                    'warehouse_qty_after' => $child_warehouse_data->qty,
                                    'cb_cost' => $child_data->cost,
                                ]);
                                $this->updateLote($lims_sale_data->id, $child_id, $data['warehouse_id'], $qtytotal);
                            } else {
                                $stock_outsale = true;
                            }
                        }
                    }
                    $product_sale['cost'] = $cost_total;
                } else {
                    if ($lims_product_data->is_variant) {
                        $lims_product_variant_data = ProductVariant::select('id', 'variant_id', 'qty')->FindExactProductWithCode($id, $product_code[$i])->first();
                        $product_sale['cost'] = $this->costoActualizadoProducto($lims_product_data->id, $lims_product_variant_data->variant_id);
                    } else {
                        $product_sale['cost'] = $this->costoActualizadoProducto($lims_product_data->id, null);
                    }
                }

                if ($sale_unit[$i] != 'n/a' && $lims_product_data->type == 'standard') {
                    $lims_sale_unit_data = Unit::where('unit_name', $sale_unit[$i])->first();
                    $sale_unit_id = $lims_sale_unit_data->id;
                    if ($lims_product_data->is_variant) {
                        $lims_product_variant_data = ProductVariant::select('id', 'variant_id', 'qty')->FindExactProductWithCode($id, $product_code[$i])->first();
                        $product_sale['variant_id'] = $lims_product_variant_data->variant_id;
                    }

                    if ($data['sale_status'] == 1 || $data['sale_status'] == 4) {
                        $quantity = $qty[$i] * 1;

                        //deduct product variant quantity if exist
                        if ($lims_product_data->is_variant) {
                            $lims_product_warehouse_data = Product_Warehouse::FindProductWithVariant($id, $lims_product_variant_data->variant_id, $data['warehouse_id'])->first();
                        } else {
                            $lims_product_warehouse_data = Product_Warehouse::FindProductWithoutVariant($id, $data['warehouse_id'])->first();
                        }
                        //deduct quantity from warehouse
                        $qtytotal = $quantity;
                        if ($lims_product_warehouse_data->qty >= $quantity) {
                            $this->updateLote($lims_sale_data->id, $id, $data['warehouse_id'], $qtytotal);
                        } else {
                            $stock_outsale = true;
                        }
                    }
                } else {
                    $sale_unit_id = 0;
                }

                if ($product_sale['variant_id']) {
                    $variant_data = Variant::select('name')->find($product_sale['variant_id']);
                    $mail_data['products'][$i] = $lims_product_data->name . ' [' . $variant_data->name . ']';
                } else {
                    $mail_data['products'][$i] = $lims_product_data->name;
                }

                if ($lims_product_data->type == 'digital') {
                    $mail_data['file'][$i] = url('/public/product/files') . '/' . $lims_product_data->file;
                } else {
                    $mail_data['file'][$i] = '';
                }

                if ($sale_unit_id) {
                    $mail_data['unit'][$i] = $lims_sale_unit_data->unit_code;
                } else {
                    $mail_data['unit'][$i] = '';
                }

                $product_sale['sale_id'] = $lims_sale_data->id;
                $product_sale['product_id'] = $id;
                $product_sale['category_id'] = $lims_product_data->category_id;
                if (empty($product_sale['category_id'])) {
                    try {
                        $defaultCategory = Category::where('is_active', true)->first();
                        $product_sale['category_id'] = $defaultCategory ? $defaultCategory->id : 1;
                        $warn = "[" . date('Y-m-d H:i:s') . "] WARNING: product_id {$id} missing category_id, using fallback category_id {$product_sale['category_id']}\n";
                        file_put_contents(storage_path('logs/pos_errors.log'), $warn, FILE_APPEND | LOCK_EX);
                    } catch (\Throwable $ex) {
                        // no bloquear si el logging falla
                        $product_sale['category_id'] = 1;
                    }
                }
                $product_sale['qty'] = $mail_data['qty'][$i] = $qty[$i];
                
                if ($sale_unit_id == 0) {
                    $lims_sale_unit_data = Unit::find($lims_product_data->sale_unit_id);
                    if ($lims_sale_unit_data)
                        $sale_unit_id = $lims_sale_unit_data->id;
                }
                $product_sale['sale_unit_id'] = $sale_unit_id;
                
                // --- CORRECCIÓN DE CÁLCULO DE PRECIOS Y TOTALES ---
                
                // 1. Reconstruimos el precio unitario original (Base) sumando el descuento unitario al precio neto recibido
                $product_sale['net_unit_price'] = number_format($net_unit_price[$i] + ($discount[$i] / $qty[$i]), 2, '.', '');
                
                // 2. Guardamos el descuento total de la línea
                $product_sale['discount'] = number_format($discount[$i], 2, '.', '');
                
                // 3. Guardamos los impuestos
                $product_sale['tax_rate'] = $tax_rate[$i];
                $product_sale['tax'] = number_format($tax[$i], 2, '.', '');
                
                $product_sale['description'] = $product_description[$i];

                if ($employee[$i] == 0) {
                    $product_sale['employee_id'] = null;
                } else {
                    $product_sale['employee_id'] = $employee[$i];
                }
                
                $role = Role::find(Auth::user()->role_id);
                if ($role->hasPermissionTo('presale-edit') && $product_sale['employee_id'] == null) {
                    // Solo buscar si el presale_id del ítem es un entero válido
                    if (is_numeric($presale[$i]) && (int)$presale[$i] > 0) {
                        $lims_presale_data = PreSale::where('status', 1)->find((int)$presale[$i]);
                        if ($lims_presale_data) {
                            $product_sale['employee_id'] = $lims_presale_data->employee_id;
                        }
                    }
                }

                // 4. CÁLCULO DEL TOTAL CORREGIDO
                // Total = (Cantidad * Precio Base) - Descuento + Impuesto
                $total_bruto = $product_sale['qty'] * $product_sale['net_unit_price'];
                $total_neto = $total_bruto - $product_sale['discount'] + $product_sale['tax'];
                
                $product_sale['total'] = number_format($total_neto, 2, '.', '');
                
                // --- FIN CORRECCIÓN ---

                $mail_data['total'][$i] = $product_sale['total'];
                
                if (!$stock_outsale) {
                    Product_Sale::create($product_sale);
                }
            } // Fin del foreach product

            if ($stock_outsale) {
                //$lims_sale_data->delete();
                $this->destroy($lims_sale_data->id);
                if ($is_ajax) {
                    return response()->json(['status' => false, 'message' => 'Venta Anulada, Revertido por insuficiente stock en uno o mas productos!']);
                }
                return redirect()->to('pos')->with('not_permitted', "Venta Anulada, Revertido por insuficiente stock en uno o mas productos!");
            }
            $account_id = null;
            $lims_pos_setting_data = PosSetting::latest()->first();

            if ($data['sale_status'] == 2) {
                $message = 'Venta agregada con éxito al borrador';
                $lims_account_data = Account::where('is_default', true)->first();
                $account_id = $lims_account_data->id;
            } else if ($data['sale_status'] == 4) {
                $lims_account_data = Account::where('name', 'Cuenta por Cobrar')->first();
                $account_id = $lims_account_data->id;
                $message = 'Venta agregada con éxito a cuentas por cobrar';
                if ($user->biller_id != null) {
                    $biller_data = Biller::find($user->biller_id);
                    $lims_account_data = Account::select('id')->find($biller_data->account_id_receivable);
                }
                $account_id = $lims_account_data->id;
            } else {
                $message = ' Venta creada con éxito';
            }

            // Evitar congelar la caja POS con peticiones SMTP lentas (solo enviar si no es POS/AJAX)
            if ($mail_data['email'] && $data['sale_status'] == 1 && empty($data['pos']) && !$is_ajax) {
                try {
                    Mail::send('mail.sale_details', $mail_data, function ($message) use ($mail_data) {
                        $message->to($mail_data['email'])->subject('Sale Details');
                    });
                } catch (\Exception $e) {}
            }

            $role = Role::find(Auth::user()->role_id);
            /** Update PreSale */
            if ($role->hasPermissionTo('presale-edit')) {
                // Sanitizar presale_id: solo procesar si es un entero válido > 0
                if (is_numeric($presale_id_val) && (int)$presale_id_val > 0 && $lims_sale_data->sale_status == '1') {
                    $lims_presale_data = PreSale::find((int)$presale_id_val);
                    if ($lims_presale_data && ($lims_presale_data->tips != null && $lims_presale_data->tips > 0)) {
                        $tip_data['sale_id'] = $lims_sale_data->id;
                        $tip_data['presale_id'] = $lims_presale_data->id;
                        $tip_data['employee_id'] = $lims_presale_data->employee_id;
                        $tip_data['amount'] = $lims_presale_data->tips;
                        Tip::create($tip_data);
                    }
                    if ($lims_presale_data) {
                        $lims_presale_data->status = 0;
                        $lims_presale_data->save();
                    }
                    foreach ($presale as $pre) {
                        // Ignorar valores no numéricos (ej: 'undefined', '', '0')
                        if (is_numeric($pre) && (int)$pre > 0) {
                            $lims_presale_data = PreSale::where('status', 1)->find((int)$pre);
                            if ($lims_presale_data) {
                                if ($lims_presale_data->tips != null && $lims_presale_data->tips > 0) {
                                    $tip_data['sale_id'] = $lims_sale_data->id;
                                    $tip_data['presale_id'] = $lims_presale_data->id;
                                    $tip_data['employee_id'] = $lims_presale_data->employee_id;
                                    $tip_data['amount'] = $lims_presale_data->tips;
                                    Tip::create($tip_data);
                                }
                                $lims_presale_data->status = 0;
                                $lims_presale_data->save();
                            }
                        }
                    }
                    $message = $message . ' Y Preventa(s) fue dado de baja';
                }
            }

            /** Marcar Proforma como Completada (quotation_status = 2) y guardar ID de la venta vinculada */
            if (!empty($lims_sale_data->quotation_id) && $lims_sale_data->sale_status == '1') {
                $lims_quotation_data = Quotation::find($lims_sale_data->quotation_id);
                if ($lims_quotation_data && $lims_quotation_data->quotation_status == 1) {
                    $lims_quotation_data->quotation_status = 2; // Enviada/Completada
                    if (Schema::hasColumn('quotations', 'sale_id')) {
                        $lims_quotation_data->sale_id = $lims_sale_data->id;
                    }
                    $lims_quotation_data->save();
                    $message = $message . ' | Proforma ' . $lims_quotation_data->reference_no . ' marcada como completada';
                }
            }

            if ($data['payment_status'] == 3 || $data['payment_status'] == 4 || ($data['payment_status'] == 2 && $data['pos'] && $data['paid_amount'] > 0)) {
                // Priorizar el facturador activo de la venta/POS para enviar cada pago a su cuenta correcta.
                $selected_biller_id = null;
                if (!empty($data['biller_id'])) {
                    $selected_biller_id = (int) $data['biller_id'];
                } elseif (!empty($lims_sale_data->biller_id)) {
                    $selected_biller_id = (int) $lims_sale_data->biller_id;
                } elseif (!empty(session('pos_biller_id'))) {
                    $selected_biller_id = (int) session('pos_biller_id');
                } elseif (!empty($user->biller_id)) {
                    $selected_biller_id = (int) $user->biller_id;
                }

                $selected_biller = null;
                if (!empty($selected_biller_id)) {
                    $selected_biller = Biller::find($selected_biller_id);
                }

                // Función helper para obtener account_id de forma segura
                $getAccountId = function($biller_account_field, $payment_method_id = null) use ($selected_biller) {
                    if ($selected_biller && !empty($selected_biller->$biller_account_field)) {
                        $account = Account::select('id as account_id')->find($selected_biller->$biller_account_field);
                        if ($account) {
                            return $account->account_id;
                        }
                    }

                    if ($payment_method_id) {
                        $account_payment = AccountPayment::where([['is_active', true], ['methodpay_id', $payment_method_id]])->first();
                        if ($account_payment) {
                            return $account_payment->account_id;
                        }
                    }

                    // Fallback: usar cuenta por defecto
                    $default_account = Account::where('is_default', true)->first();
                    return $default_account ? $default_account->id : null;
                };
                
                if (!empty($data['monto_tarjeta'])) {
                    $paying_method = 'Tarjeta_Credito_Debito';
                    $account_id = $getAccountId('account_id_tarjeta', $data['paid_by_id'] ?? 2);

                    $pago_card_cred_deb = new Payment();
                    $pago_card_cred_deb->user_id = Auth::id();
                    $pago_card_cred_deb->account_id = $account_id;
                    $pago_card_cred_deb->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_card_cred_deb->payment_reference = $data['payment_reference'];

                    $pago_card_cred_deb->amount = $data['monto_tarjeta'];
                    $pago_card_cred_deb->change = 0;
                    $pago_card_cred_deb->paying_method = $paying_method;
                    $pago_card_cred_deb->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_tarjeta'];
                    $pago_card_cred_deb->save();

                    $data_last_payment = Payment::latest()->first();
                    $data_card = new PaymentWithCreditCard();
                    $data_card->payment_id = $data_last_payment->id;
                    $data_card->customer_id = $data['customer_id'];
                    $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('customer_id', $data['customer_id'])->first();
                    if (!$lims_payment_with_credit_card_data) {
                        $data_card->customer_stripe_id = "POSEXT-" . uniqid();
                    } else {
                        $customer_id = $lims_payment_with_credit_card_data->customer_stripe_id;
                        $data_card->customer_stripe_id = $customer_id;
                    }
                    $data_card->charge_id = uniqid();
                    $data_card->number_card = $data['number_card'] ?? '';
                    $data_card->save();
                }
                if (!empty($data['monto_cheque'])) {
                    $paying_method = 'Cheque';
                    $account_id = $getAccountId('account_id_cheque', $data['paid_by_id'] ?? 3);

                    $pago_cheque = new Payment();
                    $pago_cheque->user_id = Auth::id();
                    $pago_cheque->account_id = $account_id;
                    $pago_cheque->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_cheque->payment_reference = $data['payment_reference'];

                    $pago_cheque->amount = $data['monto_cheque'];
                    $pago_cheque->change = 0;
                    $pago_cheque->paying_method = $paying_method;
                    $pago_cheque->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_cheque'];
                    $pago_cheque->save();

                    $data_last_payment = Payment::latest()->first();
                    $data_cheque = new PaymentWithCheque();
                    $data_cheque->payment_id = $data_last_payment->id;
                    $data_cheque->cheque_no = $data['cheque_no'] ?? '';
                    $data_cheque->save();
                }
                if (!empty($data['monto_vale'])) {
                    $paying_method = 'Vale';
                    $account_id = $getAccountId('account_id_vale', $data['paid_by_id'] ?? 5);

                    $pago_vale = new Payment();
                    $pago_vale->user_id = Auth::id();
                    $pago_vale->account_id = $account_id;
                    $pago_vale->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_vale->payment_reference = $data['payment_reference'];

                    $pago_vale->amount = $data['monto_vale'];
                    $pago_vale->change = 0;
                    $pago_vale->paying_method = $paying_method;
                    $pago_vale->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_vale'];
                    $pago_vale->save();
                }
                if (!empty($data['monto_otros'])) {
                    $paying_method = 'Otros';
                    $account_id = $getAccountId('account_id_otros', $data['paid_by_id'] ?? 12);

                    $pago_otros = new Payment();
                    $pago_otros->user_id = Auth::id();
                    $pago_otros->account_id = $account_id;
                    $pago_otros->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_otros->payment_reference = $data['payment_reference'];

                    $pago_otros->amount = $data['monto_otros'];
                    $pago_otros->change = 0;
                    $pago_otros->paying_method = $paying_method;
                    $pago_otros->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_otros'];
                    $pago_otros->save();
                }
                if (!empty($data['monto_pago_posterior'])) {
                    $paying_method = 'Pago_Posterior';
                    $account_id = $getAccountId('account_id_pagoposterior', $data['paid_by_id'] ?? 8);

                    $pago_posterior = new Payment();
                    $pago_posterior->user_id = Auth::id();
                    $pago_posterior->account_id = $account_id;
                    $pago_posterior->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_posterior->payment_reference = $data['payment_reference'];

                    $pago_posterior->amount = $data['monto_pago_posterior'];
                    $pago_posterior->change = 0;
                    $pago_posterior->paying_method = $paying_method;
                    $pago_posterior->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_pago_posterior'];
                    $pago_posterior->save();
                }
                if (!empty($data['monto_transferencia_bancaria'])) {
                    $paying_method = 'Transferencia_Bancaria';
                    $account_id = $getAccountId('account_id_transferenciabancaria', $data['paid_by_id'] ?? 9);

                    $pago_tranferencia_bancaria = new Payment();
                    $pago_tranferencia_bancaria->user_id = Auth::id();
                    $pago_tranferencia_bancaria->account_id = $account_id;
                    $pago_tranferencia_bancaria->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_tranferencia_bancaria->payment_reference = $data['payment_reference'];

                    $pago_tranferencia_bancaria->amount = $data['monto_transferencia_bancaria'];
                    $pago_tranferencia_bancaria->change = 0;
                    $pago_tranferencia_bancaria->paying_method = $paying_method;
                    $pago_tranferencia_bancaria->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_transferencia_bancaria'];
                    $pago_tranferencia_bancaria->save();
                }
                if (!empty($data['monto_deposito'])) {
                    // Determinar QR vs Depósito: primero por tipo_pago_btn (enviado desde el botón POS),
                    // luego por paid_by_id como fallback (IDs 6 y 11 = QR simple; 7 = Depósito)
                    $tipo_btn = $data['tipo_pago_btn'] ?? '';
                    $is_qr = ($tipo_btn === 'qr') || (!$tipo_btn && in_array($data['paid_by_id'] ?? null, [6, 11]));
                    $paying_method = $is_qr ? 'Qr_simple' : 'Deposito';
                    $account_field = $is_qr ? 'account_id_qr' : 'account_id_deposito';
                    $payment_method_id = $data['paid_by_id'] ?? 7;
                    
                    $account_id = $getAccountId($account_field, $payment_method_id);

                    $lims_customer_data = Customer::find($data['customer_id']);
                    $lims_customer_data->expense += $data['monto_deposito'];
                    $lims_customer_data->save();

                    $pago_deposito = new Payment();
                    $pago_deposito->user_id = Auth::id();
                    $pago_deposito->account_id = $account_id;
                    $pago_deposito->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_deposito->payment_reference = $data['payment_reference'];

                    $pago_deposito->amount = $data['monto_deposito'];
                    $pago_deposito->change = 0;
                    $pago_deposito->paying_method = $paying_method;
                    $pago_deposito->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_deposito'];
                    $pago_deposito->save();
                }
                if (!empty($data['monto_swift'])) {
                    $paying_method = 'Swift';
                    $account_id = $getAccountId('account_id_swift', $data['paid_by_id'] ?? 10);

                    $pago_swift = new Payment();
                    $pago_swift->user_id = Auth::id();
                    $pago_swift->account_id = $account_id;
                    $pago_swift->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_swift->payment_reference = $data['payment_reference'];

                    $pago_swift->amount = $data['monto_swift'];
                    $pago_swift->change = 0;
                    $pago_swift->paying_method = $paying_method;
                    $pago_swift->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_swift'];
                    $pago_swift->save();
                }
                if (!empty($data['monto_canal_pago'])) {
                    $paying_method = 'Canal_Pago';
                    $account_id = $getAccountId('account_id_deposito', $data['paid_by_id'] ?? 7);

                    $pago_swift = new Payment();
                    $pago_swift->user_id = Auth::id();
                    $pago_swift->account_id = $account_id;
                    $pago_swift->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_swift->payment_reference = $data['payment_reference'];

                    $pago_swift->amount = $data['monto_canal_pago'];
                    $pago_swift->change = 0;
                    $pago_swift->paying_method = $paying_method;
                    $pago_swift->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_canal_pago'];
                    $pago_swift->save();
                }
                if (!empty($data['monto_billetera'])) {
                    $paying_method = 'Billetera_Movil';
                    $account_id = $getAccountId('account_id_deposito', $data['paid_by_id'] ?? 7);

                    $pago_swift = new Payment();
                    $pago_swift->user_id = Auth::id();
                    $pago_swift->account_id = $account_id;
                    $pago_swift->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_swift->payment_reference = $data['payment_reference'];

                    $pago_swift->amount = $data['monto_billetera'];
                    $pago_swift->change = 0;
                    $pago_swift->paying_method = $paying_method;
                    $pago_swift->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_billetera'];
                    $pago_swift->save();
                }
                if (!empty($data['monto_pago_online'])) {
                    $paying_method = 'Pago_Online';
                    $account_id = $getAccountId('account_id_deposito', $data['paid_by_id'] ?? 7);

                    $pago_swift = new Payment();
                    $pago_swift->user_id = Auth::id();
                    $pago_swift->account_id = $account_id;
                    $pago_swift->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_swift->payment_reference = $data['payment_reference'];

                    $pago_swift->amount = $data['monto_pago_online'];
                    $pago_swift->change = 0;
                    $pago_swift->paying_method = $paying_method;
                    $pago_swift->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_pago_online'];
                    $pago_swift->save();
                }
                if (!empty($data['monto_debito_automatico'])) {
                    $paying_method = 'Debito_Automatico';
                    $account_id = $getAccountId('account_id_deposito', $data['paid_by_id'] ?? 7);

                    $pago_d_automatico = new Payment();
                    $pago_d_automatico->user_id = Auth::id();
                    $pago_d_automatico->account_id = $account_id;
                    $pago_d_automatico->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_d_automatico->payment_reference = $data['payment_reference'];

                    $pago_d_automatico->amount = $data['monto_debito_automatico'];
                    $pago_d_automatico->change = 0;
                    $pago_d_automatico->paying_method = $paying_method;
                    $pago_d_automatico->payment_note = $paying_method . ', monto aplicado  de: ' . $data['monto_debito_automatico'];
                    $pago_d_automatico->save();
                }
                $giftCardPaidAmount = (float) ($data['monto_gift_card'] ?? $data['balance_gift_card'] ?? 0);
                if (($data['bandera_factura_hidden'] ?? 0) == 1 && !$this->siatMethodIncludesGiftCard((int) ($data['paid_by_id'] ?? 1))) {
                    $giftCardPaidAmount = 0;
                }
                if ($giftCardPaidAmount > 0) {
                    $paying_method = 'Tarjeta_Regalo';
                    $account_id = $getAccountId('account_id_giftcard', $data['paid_by_id'] ?? 4);

                    $pago_gift_card = new Payment();
                    $pago_gift_card->user_id = Auth::id();
                    $pago_gift_card->account_id = $account_id;
                    $pago_gift_card->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_gift_card->payment_reference = $data['payment_reference'];

                    $pago_gift_card->amount = number_format($giftCardPaidAmount, 2, '.', '');
                    $pago_gift_card->change = 0;
                    $pago_gift_card->paying_method = $paying_method;
                    $pago_gift_card->payment_note = $paying_method . ', descuento aplicado  de: ' . $pago_gift_card->amount;
                    $pago_gift_card->save();

                    //reducimos el balance de la gift card usada
                    if (!empty($data['tarjeta_regalo_hidden_id'])) {
                        $update_gift_card = GiftCard::find($data['tarjeta_regalo_hidden_id']);
                        if ($update_gift_card) {
                            $update_gift_card->expense += $giftCardPaidAmount;
                            $update_gift_card->save();

                            $data_last_payment = Payment::latest()->first();
                            $data_gift_card = new PaymentWithGiftCard();
                            $data_gift_card->payment_id = $data_last_payment->id;
                            $data_gift_card->gift_card_id = $data['tarjeta_regalo_hidden_id'];
                            $data_gift_card->save();
                        }
                    }
                }
                if (!empty($data['monto_efectivo'])) {
                    $paying_method = 'Efectivo';
                    $account_id = $getAccountId('account_id', 1);

                    $pago_efectivo = new Payment();
                    $pago_efectivo->user_id = Auth::id();
                    $pago_efectivo->account_id = $account_id;
                    $pago_efectivo->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_efectivo->payment_reference = $data['payment_reference'];

                    $pago_efectivo->amount = $data['monto_efectivo'];
                    $pago_efectivo->change = $data['monto_cambio'] ?? 0;
                    $pago_efectivo->paying_method = $paying_method;
                    $pago_efectivo->payment_note = $paying_method . ', monto entregado  de: ' . $data['monto_efectivo'] . ', Cambio: ' . ($data['monto_cambio'] ?? 0);
                    $pago_efectivo->save();
                }

                // GISUL-FIX: Respaldo si la venta tiene paid_amount > 0 pero ningún monto_* individual llegó > 0
                if ((float) ($data['paid_amount'] ?? 0) > 0 && Payment::where('sale_id', $lims_sale_data->id)->count() === 0) {
                    $tipo_btn_fb = $data['tipo_pago_btn'] ?? '';
                    $paid_by_fb = (int) ($data['paid_by_id'] ?? 1);
                    if ($tipo_btn_fb === 'qr' || in_array($paid_by_fb, [6, 11])) {
                        $paying_method = 'Qr_simple';
                    } elseif ($tipo_btn_fb === 'deposito' || in_array($paid_by_fb, [7, 8])) {
                        $paying_method = 'Deposito';
                    } elseif ($paid_by_fb === 27 || $this->siatMethodIncludesGiftCard($paid_by_fb)) {
                        $paying_method = 'Tarjeta_Regalo';
                    } elseif ($paid_by_fb === 2 || $this->siatMethodIncludesCard($paid_by_fb)) {
                        $paying_method = 'Tarjeta_Credito_Debito';
                    } elseif ($paid_by_fb === 3) {
                        $paying_method = 'Cheque';
                    } else {
                        $paying_method = 'Efectivo';
                    }
                    $account_id_fb = null;
                    if ($user->biller_id != null) {
                        $biller_data = Biller::find($user->biller_id);
                        if ($biller_data) {
                            $account_id_fb = $biller_data->account_id;
                        }
                    }
                    if (!$account_id_fb) {
                        $data_ant = AccountPayment::where([['is_active', true], ['methodpay_id', $paid_by_fb ?: 1]])->first();
                        if ($data_ant) {
                            $account_id_fb = $data_ant->account_id;
                        } else {
                            $default_acc = Account::where('is_default', true)->first() ?: Account::first();
                            $account_id_fb = $default_acc ? $default_acc->id : 1;
                        }
                    }
                    $paidAmt = (float) ($data['paid_amount'] ?? 0);
                    $payingAmt = max($paidAmt, (float) ($data['paying_amount'] ?? $paidAmt));
                    $changeAmt = max(0, $payingAmt - $paidAmt);
                    $pago_fallback = new Payment();
                    $pago_fallback->user_id = Auth::id();
                    $pago_fallback->account_id = $account_id_fb;
                    $pago_fallback->sale_id = $lims_sale_data->id;
                    $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
                    $pago_fallback->payment_reference = $data['payment_reference'];
                    $pago_fallback->amount = number_format($payingAmt, 2, '.', '');
                    $pago_fallback->change = number_format($changeAmt, 2, '.', '');
                    $pago_fallback->paying_method = $paying_method;
                    $pago_fallback->payment_note = $paying_method . ', monto entregado  de: ' . $pago_fallback->amount . ', Cambio: ' . $pago_fallback->change;
                    $pago_fallback->save();
                }
            }

            if ($lims_pos_setting_data->print_order != null || $lims_pos_setting_data->print_order != 0) {
                //$this->printPre_Order($lims_pos_setting_data->print_order, $lims_sale_data->id);
            }

            //////////////////////////////////////////////////////
            // guardamos datos del cliente, porque provienen tabs facturar
            // If caller requested an AJAX preview, return printable sale HTML before SIAT/final invoicing
            if (isset($data['ajax_preview']) && $data['ajax_preview']) {
                // prepare data similar to genInvoice
                $lims_product_sale_data = Product_Sale::where('sale_id', $lims_sale_data->id)->get();
                $lims_biller_data = Biller::find($lims_sale_data->biller_id);
                $lims_warehouse_data = Warehouse::find($lims_sale_data->warehouse_id);
                $lims_customer_data = Customer::find($lims_sale_data->customer_id);
                $lims_payment_data = Payment::where('sale_id', $lims_sale_data->id)->get();
                $lims_pos_setting_data = PosSetting::latest()->first();
                $formato_fecha = GeneralSetting::currentDateFormat();
                $lims_sale_data->setAttribute('formato_fecha', "$formato_fecha H:i:s");
                $numberToWords = new NumberToWords();
                if (\App::getLocale() == 'ar' || \App::getLocale() == 'hi' || \App::getLocale() == 'vi' || \App::getLocale() == 'en-gb') {
                    $numberTransformer = $numberToWords->getNumberTransformer('en');
                } else {
                    $numberTransformer = $numberToWords->getNumberTransformer(\App::getLocale());
                }
                $cadenaCentavos = $this->obtenerParteDecimalLiteral($lims_sale_data->grand_total);
                $numberInWords = $numberTransformer->toWords($lims_sale_data->grand_total);
                $is_preview_mode = true; // Indica que es vista previa, no debe auto-imprimir ni redirigir
                $print_html = view('sale.invoice', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos', 'is_preview_mode'))->render();
                \DB::commit();
                return response()->json(['status' => true, 'sale_id' => $lims_sale_data->id, 'print_html' => $print_html, 'message' => $message]);
            }

            if (!empty($data['bandera_factura_hidden']) && ($data['sale_status'] ?? 0) != 4) {

                // Asegurar que exista token SIAT antes de emitir la factura
                if (empty(session('token_siat')) || !session('auth_siat', false)) {
                    try {
                        $this->getToken();
                    } catch (\Throwable $e) {}
                }

                $sales_tipo_doc = max(1, (int) ($data['sales_tipo_documento'] ?? $data['sales_tipo_documento_hidden'] ?? $data['documento_id_select'] ?? 1));
                $sales_caso_esp = (int) ($data['sales_caso_especial'] ?? $data['sales_caso_especial_hidden'] ?? 1);
                $sales_val_doc = $data['sales_valor_documento'] ?? ($data['sales_nit_ci'] ?? '0');
                $sales_razon = !empty($data['sales_razon_social']) ? $data['sales_razon_social'] : 'SN';
                $sales_mail = $data['sales_email'] ?? '';
                $sales_excepcion = (int) ($data['bandera_codigo_excepcion_hidden'] ?? 0);
                $sales_doc_sector = (int) ($data['bandera_codigo_documento_sector_hidden'] ?? 1);

                if ($sales_tipo_doc != 1) {
                    $text_complemento_documento = null;
                } else {
                    $text_complemento_documento = $data['sales_complemento_documento'] ?? null;
                }

                // Tabla CustomerNIT
                if ($sales_caso_esp == 1 && !empty($sales_val_doc) && $sales_val_doc != '0') {
                    $companyId = Auth::check() ? Auth::user()->company_id : ($data['company_id'] ?? null);
                    CustomerNit::withoutGlobalScope('company')->updateOrCreate(
                        [
                            'company_id'      => $companyId,
                            'valor_documento' => $sales_val_doc,
                        ],
                        [
                            'tipo_documento'        => $sales_tipo_doc,
                            'complemento_documento' => $text_complemento_documento,
                            'razon_social'          => $sales_razon ?: 'S/N',
                            'email'                 => $sales_mail,
                            'tipo_caso_especial'    => $sales_caso_esp,
                            'updated_at'            => Carbon::now(),
                        ]
                    );
                }
                // Fin tabla CustomerNit

                $obj_cliente = new CustomerSale();
                $obj_cliente->sale_id = $lims_sale_data->id;
                $obj_cliente->customer_id = $data['customer_id'];
                $obj_cliente->razon_social = $sales_razon;
                $obj_cliente->email = $sales_mail;
                if (!empty($data['codigo_fijo']))
                    $obj_cliente->codigofijo = $data['codigo_fijo'];
                else
                    $obj_cliente->codigofijo = $data['customer_id'];

                $obj_cliente->tipo_documento = $sales_tipo_doc;
                $obj_cliente->valor_documento = $sales_val_doc;
                $obj_cliente->complemento_documento = $text_complemento_documento;
                $obj_cliente->codigo_excepcion = $sales_excepcion;
                $obj_cliente->codigo_documento_sector = $sales_doc_sector;
                $obj_cliente->glosa_periodo_facturado = $data['glosa_periodo_facturado'] ?? null;
                $obj_cliente->usuario = Auth::user()->name ?? 'POS';

                // En caso de tarjeta de crédito/débito se procede enmascarar (13 a 16 dígitos).
                $metodoPagoSiat = (int) ($data['paid_by_id'] ?? 1);
                if ($this->siatMethodIncludesCard($metodoPagoSiat) && !empty($data['number_card'])) {
                    $obj_cliente->numero_tarjeta_credito_debito = $this->maskSiatCardNumber($data['number_card']);
                } else {
                    $obj_cliente->numero_tarjeta_credito_debito = null;
                }
                // Setear nro. factura y aumentamos el correlativo
                $data_biller = Biller::where('id', $data['biller_id'])->first();
                $data_p_venta = SiatPuntoVenta::where([
                    'sucursal' => $data_biller->sucursal,
                    'codigo_punto_venta' => $data_biller->punto_venta_siat
                ])->first();
                $update_p_venta = SiatPuntoVenta::where([
                    'sucursal' => $data_biller->sucursal,
                    'codigo_punto_venta' => $data_biller->punto_venta_siat
                ])->first();

                if ($data['codigo_emision_hidden'] == 1 && $data['nro_factura_manual'] != null) {
                    $obj_cliente->nro_factura_manual = $data['nro_factura_manual'];
                    $obj_cliente->fecha_manual = $data['fecha_manual'];
                    $data_credencial_cafc = CredencialCafc::where('sucursal', $data_p_venta->sucursal)
                        ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                        ->where('codigo_documento_sector', $obj_cliente->codigo_documento_sector)
                        ->where('is_active', true)->first();
                    $data_credencial_cafc->correlativo_factura += 1;
                    $data_credencial_cafc->save();
                } else {
                    if ($obj_cliente->codigo_documento_sector == 1) {
                        $obj_cliente->nro_factura = $data_p_venta->correlativo_factura ?? 1;
                        $update_p_venta->correlativo_factura = ($update_p_venta->correlativo_factura ?? 1) + 1;
                    }
                    if ($obj_cliente->codigo_documento_sector == 2) {
                        $obj_cliente->nro_factura = $data_p_venta->correlativo_alquiler ?? 1;
                        $update_p_venta->correlativo_alquiler = ($update_p_venta->correlativo_alquiler ?? 1) + 1;
                    }
                    if ($obj_cliente->codigo_documento_sector == 13) {
                        $obj_cliente->nro_factura = $data_p_venta->correlativo_servicios_basicos ?? 1;
                        $update_p_venta->correlativo_servicios_basicos = ($update_p_venta->correlativo_servicios_basicos ?? 1) + 1;

                        $obj_cliente->gestion = $data['gestion'];
                        $obj_cliente->mes = $data['mes'];
                        $obj_cliente->ciudad = $data['ciudad'];
                        $obj_cliente->zona = $data['zona'];
                        $obj_cliente->domicilio_cliente = $data['domicilio_cliente'];
                        $obj_cliente->consumo_periodo = $data['consumo_periodo'];
                        $obj_cliente->numero_medidor = $data['numero_medidor'];
                        $obj_cliente->lectura_medidor_actual = $data['lectura_medidor_actual'];
                        $obj_cliente->lectura_medidor_anterior = $data['lectura_medidor_anterior'];
                        $obj_cliente->tasa_aseo = $data['tasa_aseo'];
                        $obj_cliente->tasa_alumbrado = $data['tasa_alumbrado'];
                        $obj_cliente->otras_tasas = $data['otras_tasas'];
                        $ajusteDetalleIva = [];
                        $ajusteDetalleNoIva = [];
                        $otrosPagosDetallesNoIva = [];
                        $ajusteNoSujetoIva = 0;
                        $ajusteSujetoIva = 0;
                        $otrosPagosNoSujetoIva = 0;
                        foreach ($data['montoItemIva'] as $key => $montoIva) {
                            if ($montoIva > 0) {
                                $ajusteSujetoIva = $ajusteSujetoIva + $montoIva;
                                $ajusteDetalleIva[] = array($data["descripcionItemIva"][$key] => floatval($montoIva));
                            }
                        }
                        foreach ($data['montoItemNoIva'] as $key => $montoNoIva) {
                            if ($montoNoIva > 0) {
                                $ajusteNoSujetoIva = $ajusteNoSujetoIva + $montoNoIva;
                                $ajusteDetalleNoIva[] = array($data["descripcionItemNoIva"][$key] => floatval($montoNoIva));
                            }
                        }
                        foreach ($data['otrosMontoItemNoIva'] as $key => $otroMontoNoIva) {
                            if ($otroMontoNoIva > 0) {
                                $otrosPagosNoSujetoIva = $otrosPagosNoSujetoIva + $otroMontoNoIva;
                                $otrosPagosDetallesNoIva[] = array($data["descripcionOtroItemNoIva"][$key] => floatval($otroMontoNoIva));
                            }
                        }
                        /** Formated json Ajuste Detalle IVA */
                        $ajusteDetalleIva = json_encode($ajusteDetalleIva);
                        $ajusteDetalleIva = trim($ajusteDetalleIva, "[");
                        $ajusteDetalleIva = trim($ajusteDetalleIva, "]");
                        $ajusteDetalleIva = str_replace("},{", ",", $ajusteDetalleIva);
                        /** Formated json Ajuste Detalle No IVA */
                        $ajusteDetalleNoIva = json_encode($ajusteDetalleNoIva);
                        $ajusteDetalleNoIva = trim($ajusteDetalleNoIva, "[");
                        $ajusteDetalleNoIva = trim($ajusteDetalleNoIva, "]");
                        $ajusteDetalleNoIva = str_replace("},{", ",", $ajusteDetalleNoIva);
                        /** Formated json Otros Pagos Detalle No IVA */
                        $otrosPagosDetallesNoIva = json_encode($otrosPagosDetallesNoIva);
                        $otrosPagosDetallesNoIva = trim($otrosPagosDetallesNoIva, "[");
                        $otrosPagosDetallesNoIva = trim($otrosPagosDetallesNoIva, "]");
                        $otrosPagosDetallesNoIva = str_replace("},{", ",", $otrosPagosDetallesNoIva);

                        $obj_cliente->ajuste_sujeto_iva = (float) $ajusteSujetoIva;
                        $obj_cliente->detalle_ajuste_sujeto_iva = $ajusteDetalleIva;
                        $obj_cliente->ajuste_no_sujeto_iva = (float) $ajusteNoSujetoIva;
                        $obj_cliente->detalle_ajuste_no_sujeto_iva = $ajusteDetalleNoIva;
                        $obj_cliente->otros_pagos_no_sujeto_iva = (float) $otrosPagosNoSujetoIva;
                        $obj_cliente->detalle_otros_pagos_no_sujeto_iva = $otrosPagosDetallesNoIva;
                        
                        if ($data['montoLey1886_hidden'] > 0) {
                            $obj_cliente->monto_descuento_ley_1886 = $data['montoLey1886_hidden'];
                            $obj_cliente->beneficiario_ley_1886 = $data['sales_valor_documento'];
                        } else {
                            $obj_cliente->monto_descuento_ley_1886 = 0;
                            $obj_cliente->beneficiario_ley_1886 = 0;
                        }
                        if ($data['montoTasaDignidad_hidden'] > 0)
                            $obj_cliente->monto_descuento_tarifa_dignidad = $data['montoTasaDignidad_hidden'];
                        else
                            $obj_cliente->monto_descuento_tarifa_dignidad = 0;
                    }
                }

                $obj_cliente->tipo_caso_especial = $sales_caso_esp;
                $obj_cliente->tipo_metodo_pago = $data['paid_by_id'] ?? 1;
                if ($data['codigo_emision_hidden'] == 1) {
                    // Emisión ONLINE
                    $obj_cliente->estado_factura = "CONTINGENCIA";
                }

                if ($data['codigo_emision_hidden'] == 3) {
                    // Emisión MASIVA
                    $obj_cliente->estado_factura = "MASIVO";
                }


                $obj_cliente->sucursal = $data_p_venta->sucursal;
                $obj_cliente->codigo_punto_venta = $data_p_venta->codigo_punto_venta;
                $obj_cliente->save();

                // En modo AJAX (preview de paso 1 en POS o sin factura SIAT): retornamos gen_invoice para vista previa
                if ($is_ajax && (!empty($data['ajax_preview']) || empty($data['bandera_factura_hidden']))) {
                    $update_p_venta->save();
                    \DB::commit();
                    $print_url = url('sales/gen_invoice/' . $lims_sale_data->id);
                    $print_html = '<iframe src="' . $print_url . '" style="width:100%; height:500px; border:none;"></iframe>';
                    return response()->json([
                        'status'          => true,
                        'sale_id'         => $lims_sale_data->id,
                        'reference_no'    => $lims_sale_data->reference_no,
                        'print_sale_note' => (bool) ($lims_pos_setting_data->print ?? false),
                        'print_html'      => $print_html,
                    ]);
                }

                if ($data['codigo_emision_hidden'] == 3) {
                    $message = $message . '\n Venta facturada en modo masiva. ';
                } else {
                    // Caso Modo Offline
                    if ($data_p_venta->modo_contingencia == true) {
                        if ($obj_cliente->codigo_documento_sector == 1) {
                            $respuesta = $this->generarFacturaIndividualOffline($lims_sale_data->id, 1);
                        }
                        if ($obj_cliente->codigo_documento_sector == 13) {
                            $respuesta = $this->generarFacturaServicioBasicoOffline($lims_sale_data->id, 1);
                        }
                        if ($obj_cliente->codigo_documento_sector == 2) {
                            $respuesta = $this->generarFacturaAlquilerOffline($lims_sale_data->id, 1);
                        }
                        if ($respuesta['status']) {
                            $update_p_venta->save();
                            \DB::commit();
                            $print_url = url('sales/imprimir_factura/' . $lims_sale_data->id);
                            if ($is_ajax) {
                                $print_html = '<iframe src="' . $print_url . '" style="width:100%; height:500px; border:none;"></iframe>';
                                return response()->json([
                                    'status'     => true,
                                    'sale_id'    => $lims_sale_data->id,
                                    'print_url'  => $print_url,
                                    'print_html' => $print_html,
                                    'message'    => $respuesta['mensaje']
                                ]);
                            }
                            return redirect($print_url)->with('message', $respuesta['mensaje']);
                        } else {
                            // Falló la generación de factura en contingencia: eliminar registro CustomerSale para que quede lista para volver a facturarse
                            $obj_cliente->delete();
                            \DB::commit();
                            $message .= " Venta registrada como Nota de Venta (Pendiente Facturación: " . ($respuesta['mensaje'] ?? 'Error SIAT') . ")";
                            if ($is_ajax) {
                                return response()->json([
                                    'status'     => true,
                                    'siat_error' => true,
                                    'sale_id'    => $lims_sale_data->id,
                                    'print_url'  => url('sales/gen_invoice/' . $lims_sale_data->id),
                                    'message'    => "Venta registrada como Nota de Venta (Pendiente Facturación: " . ($respuesta['mensaje'] ?? 'Error contingencia SIAT') . ")"
                                ]);
                            }
                            return redirect('sales/gen_invoice/' . $lims_sale_data->id)->with('message', $message);
                        }
                    } else {
                        // Validación obligatoria de NIT en SIAT antes de emitir factura en línea
                        if ((int) ($obj_cliente->tipo_documento ?? 0) === 5 && (int) ($obj_cliente->tipo_caso_especial ?? 1) === 1) {
                            $nitCheck = $this->validarNitEnSiatObligatorio($obj_cliente->valor_documento ?? '');
                            if (!$nitCheck['valid']) {
                                Log::warning('POS store: emisión bloqueada por NIT inválido en SIAT', [
                                    'sale_id' => $lims_sale_data->id,
                                    'nit' => $obj_cliente->valor_documento,
                                    'codigo' => $nitCheck['codigo'],
                                    'descripcion' => $nitCheck['descripcion'],
                                ]);
                                $obj_cliente->delete();
                                \DB::rollback();
                                if ($is_ajax) {
                                    return response()->json([
                                        'status' => false,
                                        'nit_invalido' => true,
                                        'message' => $nitCheck['message'],
                                    ], 422);
                                }
                                return redirect()->back()->with('not_permitted', $nitCheck['message']);
                            }
                            if ((int) $obj_cliente->codigo_excepcion !== 0) {
                                $obj_cliente->codigo_excepcion = 0;
                                $obj_cliente->save();
                            }
                        }

                        // Procedemos a llamar la funcion, para generar la factura
                        if ($obj_cliente->codigo_documento_sector == 1) {
                            // Toggle por Ajustes -> POS -> "CUFD Centralizado"
                            if (($lims_pos_setting_data->cufd_centralizado ?? 0) == 1) {
                                \Log::info('═══════════════════════════════════════════════════════');
                                \Log::info('FACTURACIÓN: Usando endpoint COMISIONISTA (CUFD Centralizado = 1)');
                                \Log::info('Sale ID: ' . $lims_sale_data->id);
                                \Log::info('═══════════════════════════════════════════════════════');
                                $respuesta = $this->generarFacturaIndividualComisionista($lims_sale_data->id);
                            } else {
                                \Log::info('═══════════════════════════════════════════════════════');
                                \Log::info('FACTURACIÓN: Usando endpoint ESTÁNDAR (CUFD Centralizado = 0)');
                                \Log::info('Sale ID: ' . $lims_sale_data->id);
                                \Log::info('═══════════════════════════════════════════════════════');
                                $respuesta = $this->generarFacturaIndividual($lims_sale_data->id);
                            }
                        }
                        if ($obj_cliente->codigo_documento_sector == 2) {
                            $respuesta = $this->generarFacturaIndividualAlquiler($lims_sale_data->id);
                        }
                        if ($obj_cliente->codigo_documento_sector == 13) {
                            $respuesta = $this->generarFacturaServicioBasico($lims_sale_data->id);
                        }
                        if ($respuesta['status']) {
                            // Modo comisionista: el nro. de factura lo asigna el servidor central,
                            // por lo que el correlativo local debe resincronizarse con ese valor
                            // para que la siguiente venta no repita ni se desfase.
                            if (!empty($respuesta['nro_factura_central']) && (int) $update_p_venta->correlativo_factura < ((int) $respuesta['nro_factura_central'] + 1)) {
                                $update_p_venta->correlativo_factura = (int) $respuesta['nro_factura_central'] + 1;
                            }
                            $update_p_venta->save();
                            \DB::commit();

                            $print_url = url('sales/imprimir_factura/' . $lims_sale_data->id);
                            if ($is_ajax) {
                                $print_html = '<iframe src="' . $print_url . '" style="width:100%; height:500px; border:none;"></iframe>';
                                return response()->json([
                                    'status'     => true,
                                    'sale_id'    => $lims_sale_data->id,
                                    'print_url'  => $print_url,
                                    'print_html' => $print_html,
                                    'message'    => $respuesta['mensaje']
                                ]);
                            }
                            return redirect($print_url)->with('message', $respuesta['mensaje']);
                        } else {
                            // Falló la generación de factura en contingencia: eliminar registro CustomerSale para que quede lista para volver a facturarse
                            $obj_cliente->delete();
                            \DB::commit();
                            $message .= " Venta registrada como Nota de Venta (Pendiente Facturación: " . ($respuesta['mensaje'] ?? 'Error SIAT') . ")";
                            if ($is_ajax) {
                                return response()->json([
                                    'status'     => true,
                                    'siat_error' => true,
                                    'sale_id'    => $lims_sale_data->id,
                                    'print_url'  => url('sales/gen_invoice/' . $lims_sale_data->id),
                                    'message'    => "Venta registrada como Nota de Venta (Pendiente Facturación: " . ($respuesta['mensaje'] ?? 'Error SIAT') . ")"
                                ]);
                            }
                            return redirect('sales/gen_invoice/' . $lims_sale_data->id)->with('message', $message);
                        }
                    }
                }
            }
            \DB::commit();
            // Respuesta AJAX para flujo no-SIAT
            if ($is_ajax) {
                $print_url = url('sales/gen_invoice/' . $lims_sale_data->id);
                $print_html = '<iframe src="' . $print_url . '" style="width:100%; height:500px; border:none;"></iframe>';
                return response()->json([
                    'status'          => true,
                    'sale_id'         => $lims_sale_data->id,
                    'reference_no'    => $lims_sale_data->reference_no,
                    'print_url'       => $print_url,
                    'print_sale_note' => (bool) ($lims_pos_setting_data->print ?? false),
                    'print_html'      => $print_html,
                ]);
            }
            if ($lims_sale_data->sale_status == '1' || $lims_sale_data->sale_status == '4') {
                $data['pos'] = $lims_pos_setting_data->print;
                if ($data['pos']) {
                    if ($lims_pos_setting_data->type_print == 4 || $lims_pos_setting_data->type_print == 5 || $lims_pos_setting_data->type_print == 7) {
                        return redirect()->to('pos')->with(['printsale' => true, 'saleid' => $lims_sale_data->id]);
                    } else {
                        return redirect('sales/gen_invoice/' . $lims_sale_data->id);
                    }
                } else {
                    return redirect()->to('pos');
                }
            } elseif ($data['pos']) {
                return redirect()->to('pos');
            } else {
                return redirect()->to('sales');
            }
        } catch (\Throwable $e) {
            \DB::rollback();

            $error_message = 'Falló al registrar la venta';

            // Escribir detalle del error en un log específico para depuración rápida
            try {
                $logPath = storage_path('logs/pos_errors.log');
                $content = "[" . date('Y-m-d H:i:s') . "] ERROR en SaleController::store - " . $e->getMessage() . "\n" . $e->__toString() . "\n\n";
                file_put_contents($logPath, $content, FILE_APPEND | LOCK_EX);
            } catch (\Throwable $writeEx) {
                // No bloquear la ejecución si falla el log
            }

            // Si es petición AJAX, retornar JSON con mensaje (el detalle está en el log)
            if ($is_ajax || $request->ajax() || $request->wantsJson() || (isset($request->ajax_preview) && $request->ajax_preview)) {
                return response()->json([
                    'status' => false,
                    'message' => $error_message . ': ' . $e->getMessage()
                ], 500);
            }

            return redirect()->to('sales')->with('not_permitted', $error_message);
        }
    }

    /**
     * Endpoint AJAX del POS para crear una venta sin redirigir.
     * El frontend recibe {status, sale_id, print_html} como JSON.
     */
    public function storeAjax(Request $request)
    {
        $request->merge(['_ajax_flag' => '1']);
        return $this->store($request);
    }

    /**
     * Endpoint AJAX para finalizar la facturación SIAT de una venta ya guardada.
     * El frontend llama a este endpoint en el tercer paso del modal.
     */
    public function finalizeAjax(Request $request)
    {
        $sale_id = $request->input('sale_id');
        if (!$sale_id) {
            return response()->json(['status' => false, 'message' => 'sale_id requerido']);
        }

        // Lock atómico por venta para impedir doble emisión concurrente (doble clic / doble petición)
        $lock = \Illuminate\Support\Facades\Cache::lock('siat_finalize_sale_' . $sale_id, 30);
        if (!$lock->get()) {
            Log::warning('POS finalizeAjax: emisión duplicada bloqueada por lock concurrente', [
                'sale_id' => $sale_id,
                'user_id' => optional(Auth::user())->id,
            ]);
            return response()->json([
                'status' => false,
                'message' => 'Ya existe una emisión de factura en curso para esta venta. Espere unos segundos y actualice la tabla.',
            ], 409);
        }

        try {
            // Verificar si la venta YA tiene una factura vigente/activa para evitar duplicados en SIAT
            $existingInvoice = CustomerSale::where('sale_id', $sale_id)->first();
            if ($existingInvoice) {
                $estadoExistente = strtoupper(trim((string) ($existingInvoice->estado_factura ?? '')));
                $estadosReemitibles = ['', 'ANULADO', 'RECHAZADA', 'RECHAZADA NO VALIDA', 'ERROR'];
                if (!in_array($estadoExistente, $estadosReemitibles, true) && (!empty($existingInvoice->cuf) || !empty($existingInvoice->nro_factura))) {
                    Log::warning('POS finalizeAjax: intento de emitir factura sobre venta ya facturada', [
                        'sale_id' => $sale_id,
                        'nro_factura' => $existingInvoice->nro_factura,
                        'cuf' => $existingInvoice->cuf,
                        'estado_factura' => $estadoExistente,
                    ]);
                    return response()->json([
                        'status' => false,
                        'message' => 'Esta venta ya cuenta con una factura activa (#' . ($existingInvoice->nro_factura ?? 'N/A') . ' - ' . $estadoExistente . '). No se puede emitir dos veces.',
                    ], 409);
                }
            }

            \DB::beginTransaction();

            // Asegurar que exista token SIAT antes de emitir la factura
            if (empty(session('token_siat')) || !session('auth_siat', false)) {
                try {
                    $this->getToken();
                } catch (\Throwable $e) {
                    // El proceso de factura manejará el estado offline / contingencia si aplica
                }
            }

            Log::info('POS finalizeAjax: inicio de paso 3', [
                'sale_id' => $sale_id,
                'biller_id' => $request->input('biller_id'),
                'codigo_emision_hidden' => $request->input('codigo_emision_hidden'),
                'bandera_codigo_documento_sector_hidden' => $request->input('bandera_codigo_documento_sector_hidden'),
                'customer_id' => $request->input('customer_id'),
                'user_id' => optional(Auth::user())->id,
            ]);
            $this->writePosSiatDebug('POS finalizeAjax: inicio de paso 3', [
                'sale_id' => $sale_id,
                'biller_id' => $request->input('biller_id'),
                'codigo_emision_hidden' => $request->input('codigo_emision_hidden'),
                'bandera_codigo_documento_sector_hidden' => $request->input('bandera_codigo_documento_sector_hidden'),
                'customer_id' => $request->input('customer_id'),
                'user_id' => optional(Auth::user())->id,
            ]);
            if (!$sale_id) {
                return response()->json(['status' => false, 'message' => 'sale_id requerido']);
            }
            $lims_sale_data = Sale::find($sale_id);
            if (!$lims_sale_data) {
                return response()->json(['status' => false, 'message' => 'Venta no encontrada']);
            }

            $data = $request->all();
            if (isset($data['sale_note']) && $data['sale_note'] !== '') {
                $lims_sale_data->sale_note = $data['sale_note'];
                $lims_sale_data->save();
            }

            // ─── Normalizar campos cuyo hidden nunca es seteado por JS ──────────
            $tipo_documento_val = max(1, (int) ($data['sales_tipo_documento'] ?? $data['sales_tipo_documento_hidden'] ?? 1));
            $caso_especial_val  = (int) ($data['sales_caso_especial'] ?? $data['sales_caso_especial_hidden'] ?? 1);
            $sector_val         = (int) ($data['bandera_codigo_documento_sector_hidden'] ?? 1);
            $excepcion_val      = (int) ($data['bandera_codigo_excepcion_hidden'] ?? 0);
            $metodo_pago_val    = max(1, (int) ($data['paid_by_id'] ?? 1));

            Log::info('POS finalizeAjax: campos normalizados', [
                'sale_id' => $sale_id,
                'tipo_documento' => $tipo_documento_val,
                'caso_especial' => $caso_especial_val,
                'codigo_documento_sector' => $sector_val,
                'codigo_excepcion' => $excepcion_val,
                'tipo_metodo_pago' => $metodo_pago_val,
            ]);

            // ─── Eliminar CustomerSale previo si existe (reintento) ───────────
            CustomerSale::where('sale_id', $sale_id)->delete();

            // ─── Complemento documento ────────────────────────────────────────
            $text_complemento_documento = ($tipo_documento_val == 1)
                ? ($data['sales_complemento_documento'] ?? null)
                : null;

            // ─── CustomerNit (upsert) ─────────────────────────────────────────
            if ($caso_especial_val == 1 && !empty($data['sales_valor_documento']) && $data['sales_valor_documento'] != '0') {
                $companyId = Auth::check() ? Auth::user()->company_id : ($data['company_id'] ?? null);
                CustomerNit::withoutGlobalScope('company')->updateOrCreate(
                    [
                        'company_id'      => $companyId,
                        'valor_documento' => $data['sales_valor_documento'],
                    ],
                    [
                        'tipo_documento'        => $tipo_documento_val,
                        'complemento_documento' => $text_complemento_documento,
                        'razon_social'          => $data['sales_razon_social'] ?? 'S/N',
                        'email'                 => $data['sales_email'] ?? null,
                        'tipo_caso_especial'    => $caso_especial_val,
                        'updated_at'            => Carbon::now(),
                    ]
                );
            }

            // ─── CustomerSale ─────────────────────────────────────────────────
            $obj_cliente = new CustomerSale();
            $obj_cliente->sale_id     = $sale_id;
            $obj_cliente->customer_id = $data['customer_id'] ?? 1;
            $obj_cliente->razon_social = $data['sales_razon_social'] ?? 'S/N';
            $obj_cliente->email        = $data['sales_email'] ?? null;
            $obj_cliente->codigofijo   = !empty($data['codigo_fijo']) ? $data['codigo_fijo'] : ($data['customer_id'] ?? 1);

            $obj_cliente->tipo_documento          = $tipo_documento_val;
            $obj_cliente->valor_documento         = $data['sales_valor_documento'] ?? '';
            $obj_cliente->complemento_documento   = $text_complemento_documento;
            $obj_cliente->codigo_excepcion        = $excepcion_val;
            $obj_cliente->codigo_documento_sector = $sector_val;
            $obj_cliente->glosa_periodo_facturado = $data['glosa_periodo_facturado'] ?? null;
            $obj_cliente->usuario                 = Auth::user()->name;
            $obj_cliente->tipo_caso_especial      = $caso_especial_val;
            $obj_cliente->tipo_metodo_pago        = $metodo_pago_val;

            // Tarjeta de crédito/débito – enmascarar número (13 a 16 dígitos) solo si método incluye tarjeta
            if ($this->siatMethodIncludesCard($metodo_pago_val) && !empty($data['number_card'])) {
                $obj_cliente->numero_tarjeta_credito_debito = $this->maskSiatCardNumber($data['number_card']);
            } else {
                $obj_cliente->numero_tarjeta_credito_debito = null;
            }

            // ─── Punto de venta y correlativo de factura ──────────────────────
            $biller_id_val = $data['biller_id'] ?? $lims_sale_data->biller_id;
            $data_biller   = Biller::find($biller_id_val);
            if (!$data_biller) {
                \DB::rollback();
                return response()->json(['status' => false, 'message' => 'Biller no encontrado (id: ' . $biller_id_val . ')']);
            }
            $data_p_venta = SiatPuntoVenta::where([
                'sucursal'           => $data_biller->sucursal,
                'codigo_punto_venta' => $data_biller->punto_venta_siat,
            ])->first();

            Log::info('POS finalizeAjax: punto de venta resuelto', [
                'sale_id' => $sale_id,
                'biller_id' => $data_biller->id,
                'biller_sucursal' => $data_biller->sucursal,
                'biller_punto_venta_siat' => $data_biller->punto_venta_siat,
                'siat_punto_encontrado' => (bool) $data_p_venta,
            ]);

            if (!$data_p_venta) {
                \DB::rollback();
                return response()->json(['status' => false, 'message' => 'Punto de venta SIAT no encontrado para sucursal ' . $data_biller->sucursal]);
            }
            $update_p_venta = SiatPuntoVenta::where([
                'sucursal'           => $data_biller->sucursal,
                'codigo_punto_venta' => $data_biller->punto_venta_siat,
            ])->first();

            if (($data['codigo_emision_hidden'] ?? 0) == 1 && !empty($data['nro_factura_manual'])) {
                $obj_cliente->nro_factura_manual = $data['nro_factura_manual'];
                $obj_cliente->fecha_manual       = $data['fecha_manual'];
                $data_credencial_cafc = CredencialCafc::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->where('codigo_documento_sector', $obj_cliente->codigo_documento_sector)
                    ->where('is_active', true)->first();
                if ($data_credencial_cafc) {
                    $data_credencial_cafc->correlativo_factura += 1;
                    $data_credencial_cafc->save();
                }
            } else {
                if ($obj_cliente->codigo_documento_sector == 1) {
                    $obj_cliente->nro_factura = $data_p_venta->correlativo_factura ?? 1;
                    $update_p_venta->correlativo_factura = ($update_p_venta->correlativo_factura ?? 1) + 1;
                } elseif ($obj_cliente->codigo_documento_sector == 2) {
                    $obj_cliente->nro_factura = $data_p_venta->correlativo_alquiler ?? 1;
                    $update_p_venta->correlativo_alquiler = ($update_p_venta->correlativo_alquiler ?? 1) + 1;
                } elseif ($obj_cliente->codigo_documento_sector == 13) {
                    $obj_cliente->nro_factura = $data_p_venta->correlativo_servicios_basicos ?? 1;
                    $update_p_venta->correlativo_servicios_basicos = ($update_p_venta->correlativo_servicios_basicos ?? 1) + 1;
                    // Campos exclusivos de servicios básicos
                    $obj_cliente->gestion                  = $data['gestion'] ?? null;
                    $obj_cliente->mes                      = $data['mes'] ?? null;
                    $obj_cliente->ciudad                   = $data['ciudad'] ?? null;
                    $obj_cliente->zona                     = $data['zona'] ?? null;
                    $obj_cliente->domicilio_cliente        = $data['domicilio_cliente'] ?? null;
                    $obj_cliente->consumo_periodo          = $data['consumo_periodo'] ?? null;
                    $obj_cliente->numero_medidor           = $data['numero_medidor'] ?? null;
                    $obj_cliente->lectura_medidor_actual   = $data['lectura_medidor_actual'] ?? null;
                    $obj_cliente->lectura_medidor_anterior = $data['lectura_medidor_anterior'] ?? null;
                    $obj_cliente->tasa_aseo                = $data['tasa_aseo'] ?? null;
                    $obj_cliente->tasa_alumbrado           = $data['tasa_alumbrado'] ?? null;
                    $obj_cliente->otras_tasas              = $data['otras_tasas'] ?? null;
                    // Ajustes IVA / No IVA
                    $ajusteDetalleIva = []; $ajusteDetalleNoIva = []; $otrosPagosDetallesNoIva = [];
                    $ajusteNoSujetoIva = 0; $ajusteSujetoIva = 0; $otrosPagosNoSujetoIva = 0;
                    if (!empty($data['montoItemIva'])) {
                        foreach ($data['montoItemIva'] as $key => $montoIva) {
                            if ($montoIva > 0) { $ajusteSujetoIva += $montoIva; $ajusteDetalleIva[] = [$data["descripcionItemIva"][$key] => floatval($montoIva)]; }
                        }
                    }
                    if (!empty($data['montoItemNoIva'])) {
                        foreach ($data['montoItemNoIva'] as $key => $montoNoIva) {
                            if ($montoNoIva > 0) { $ajusteNoSujetoIva += $montoNoIva; $ajusteDetalleNoIva[] = [$data["descripcionItemNoIva"][$key] => floatval($montoNoIva)]; }
                        }
                    }
                    if (!empty($data['otrosMontoItemNoIva'])) {
                        foreach ($data['otrosMontoItemNoIva'] as $key => $otroMontoNoIva) {
                            if ($otroMontoNoIva > 0) { $otrosPagosNoSujetoIva += $otroMontoNoIva; $otrosPagosDetallesNoIva[] = [$data["descripcionOtroItemNoIva"][$key] => floatval($otroMontoNoIva)]; }
                        }
                    }
                    $fmtJson = function ($arr) { $j = json_encode($arr); $j = trim($j, "[]"); return str_replace("},{", ",", $j); };
                    $obj_cliente->ajuste_sujeto_iva                      = (float) $ajusteSujetoIva;
                    $obj_cliente->detalle_ajuste_sujeto_iva              = $fmtJson($ajusteDetalleIva);
                    $obj_cliente->ajuste_no_sujeto_iva                   = (float) $ajusteNoSujetoIva;
                    $obj_cliente->detalle_ajuste_no_sujeto_iva           = $fmtJson($ajusteDetalleNoIva);
                    $obj_cliente->otros_pagos_no_sujeto_iva              = (float) $otrosPagosNoSujetoIva;
                    $obj_cliente->detalle_otros_pagos_no_sujeto_iva      = $fmtJson($otrosPagosDetallesNoIva);
                    if (!empty($data['montoLey1886_hidden']) && $data['montoLey1886_hidden'] > 0) {
                        $obj_cliente->monto_descuento_ley_1886  = $data['montoLey1886_hidden'];
                        $obj_cliente->beneficiario_ley_1886     = $data['sales_valor_documento'];
                    } else { $obj_cliente->monto_descuento_ley_1886 = 0; $obj_cliente->beneficiario_ley_1886 = 0; }
                    $obj_cliente->monto_descuento_tarifa_dignidad = (!empty($data['montoTasaDignidad_hidden']) && $data['montoTasaDignidad_hidden'] > 0) ? $data['montoTasaDignidad_hidden'] : 0;
                }
            }

            // Estado factura según modo emisión
            if (($data['codigo_emision_hidden'] ?? 0) == 1) $obj_cliente->estado_factura = "CONTINGENCIA";
            if (($data['codigo_emision_hidden'] ?? 0) == 3) $obj_cliente->estado_factura = "MASIVO";

            $obj_cliente->sucursal           = $data_p_venta->sucursal;
            $obj_cliente->codigo_punto_venta = $data_p_venta->codigo_punto_venta;
            $obj_cliente->save();

            // ─── Generación del DFe ───────────────────────────────────────────
            $respuesta = null;

            if (($data['codigo_emision_hidden'] ?? 0) == 3) {
                // Modo masivo: no genera DFe en línea
                $update_p_venta->save();
                \DB::commit();
                return response()->json([
                    'status'    => true,
                    'sale_id'   => $sale_id,
                    'message'   => 'Venta facturada en modo masiva.',
                    'print_url' => url('sales/imprimir_factura/' . $sale_id),
                ]);
            }

            if ($data_p_venta->modo_contingencia) {
                Log::info('POS finalizeAjax: generación en modo OFFLINE', [
                    'sale_id' => $sale_id,
                    'codigo_documento_sector' => $obj_cliente->codigo_documento_sector,
                ]);
                if ($obj_cliente->codigo_documento_sector == 1) {
                    Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $respuesta = $this->generarFacturaIndividualOffline($sale_id, 1);
                } elseif ($obj_cliente->codigo_documento_sector == 13) {
                    Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaServicioBasicoOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaServicioBasicoOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $respuesta = $this->generarFacturaServicioBasicoOffline($sale_id, 1);
                } elseif ($obj_cliente->codigo_documento_sector == 2) {
                    Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaAlquilerOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaAlquilerOffline', 'endpoint' => '/factura.venta/factura.individual.offline/gestionada']);
                    $respuesta = $this->generarFacturaAlquilerOffline($sale_id, 1);
                }
            } else {
                // Validación obligatoria de NIT en SIAT antes de emitir factura en línea
                if ((int) ($obj_cliente->tipo_documento ?? 0) === 5 && (int) ($obj_cliente->tipo_caso_especial ?? 1) === 1) {
                    $nitCheck = $this->validarNitEnSiatObligatorio($obj_cliente->valor_documento ?? '');
                    if (!$nitCheck['valid']) {
                        Log::warning('POS finalizeAjax: emisión bloqueada por NIT inválido en SIAT', [
                            'sale_id' => $sale_id,
                            'nit' => $obj_cliente->valor_documento,
                            'codigo' => $nitCheck['codigo'],
                            'descripcion' => $nitCheck['descripcion'],
                        ]);
                        $obj_cliente->delete();
                        \DB::rollback();
                        return response()->json([
                            'status' => false,
                            'nit_invalido' => true,
                            'message' => $nitCheck['message'],
                        ], 422);
                    }
                    if ((int) $obj_cliente->codigo_excepcion !== 0) {
                        $obj_cliente->codigo_excepcion = 0;
                        $obj_cliente->save();
                    }
                }

                $lims_pos_setting_data = PosSetting::latest()->first();
                Log::info('POS finalizeAjax: generación en modo normal', [
                    'sale_id' => $sale_id,
                    'codigo_documento_sector' => $obj_cliente->codigo_documento_sector,
                    'cufd_centralizado' => (int) ($lims_pos_setting_data->cufd_centralizado ?? 0),
                    'modo_contingencia' => (bool) $data_p_venta->modo_contingencia,
                ]);
                if ($obj_cliente->codigo_documento_sector == 1) {
                    if (($lims_pos_setting_data->cufd_centralizado ?? 0) != 0) {
                        Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualComisionista', 'endpoint' => '/factura.venta/factura.individual.comisionista']);
                        $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualComisionista', 'endpoint' => '/factura.venta/factura.individual.comisionista']);
                        $respuesta = $this->generarFacturaIndividualComisionista($sale_id);
                    } else {
                        Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividual', 'endpoint' => '/factura.venta/factura.individual']);
                        $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividual', 'endpoint' => '/factura.venta/factura.individual']);
                        $respuesta = $this->generarFacturaIndividual($sale_id);
                    }
                } elseif ($obj_cliente->codigo_documento_sector == 2) {
                    Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualAlquiler', 'endpoint' => '/factura.venta/factura.individual']);
                    $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaIndividualAlquiler', 'endpoint' => '/factura.venta/factura.individual']);
                    $respuesta = $this->generarFacturaIndividualAlquiler($sale_id);
                } elseif ($obj_cliente->codigo_documento_sector == 13) {
                    Log::info('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaServicioBasico', 'endpoint' => '/factura.venta/factura.individual']);
                    $this->writePosSiatDebug('POS finalizeAjax: servicio SIAT seleccionado', ['sale_id' => $sale_id, 'metodo' => 'generarFacturaServicioBasico', 'endpoint' => '/factura.venta/factura.individual']);
                    $respuesta = $this->generarFacturaServicioBasico($sale_id);
                }
            }

            Log::info('POS finalizeAjax: resultado de generación DFe', [
                'sale_id' => $sale_id,
                'status' => (bool) ($respuesta['status'] ?? false),
                'mensaje' => $respuesta['mensaje'] ?? null,
            ]);

            if ($respuesta && $respuesta['status']) {
                // Modo comisionista: el nro. de factura lo asigna el servidor central,
                // por lo que el correlativo local debe resincronizarse con ese valor
                // para que la siguiente venta no repita ni se desfase.
                if (!empty($respuesta['nro_factura_central']) && (int) $update_p_venta->correlativo_factura < ((int) $respuesta['nro_factura_central'] + 1)) {
                    $update_p_venta->correlativo_factura = (int) $respuesta['nro_factura_central'] + 1;
                }
                $update_p_venta->save();
                \DB::commit();
                return response()->json([
                    'status'    => true,
                    'sale_id'   => $sale_id,
                    'message'   => $respuesta['mensaje'] ?? 'Factura generada correctamente',
                    'print_url' => url('sales/imprimir_factura/' . $sale_id),
                ]);
            }

            // DFe falló: revertir CustomerSale pero mantener la venta
            $obj_cliente->delete();
            \DB::rollback();
            return response()->json([
                'status'  => false,
                'message' => ($respuesta['mensaje'] ?? 'Error al generar la factura'),
            ]);

        } catch (\Throwable $e) {
            \DB::rollback();
            \Log::error('POS finalizeAjax: excepción no controlada', [
                'sale_id' => $request->input('sale_id'),
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['status' => false, 'message' => 'Error: ' . $e->getMessage()]);
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Devuelve el HTML actualizado de las últimas ventas para el modal de Ventas Recientes en POS
     */
    public function getRecentSalesAjax(Request $request)
    {
        if (!Auth::check()) {
            return response()->json(['status' => false, 'message' => 'No autorizado'], 401);
        }

        $user = Auth::user();
        $all_permission = [];
        if ($user && $user->role_id) {
            $all_permission = \DB::table('permissions')
                ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_id', $user->role_id)
                ->pluck('permissions.name')
                ->toArray();
        }

        if ($user && $user->role_id > 2 && config('staff_access') == 'own') {
            $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')
                ->where([
                    ['sale_status', 1],
                    ['user_id', $user->id],
                ])->orderBy('id', 'desc')->take(20)->get();
        } else {
            $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')
                ->where('sale_status', 1)->orderBy('id', 'desc')->take(20)->get();
        }

        $saleIds = $recent_sale->pluck('id')->toArray();
        $customerSales = \DB::table('customer_sales')->whereIn('sale_id', $saleIds)->get()->keyBy('sale_id');
        $customerIds = $recent_sale->pluck('customer_id')->filter()->unique()->toArray();
        $customers = \DB::table('customers')->whereIn('id', $customerIds)->get()->keyBy('id');

        $html = view('sale.recent_sales_rows', compact('recent_sale', 'customerSales', 'customers', 'all_permission'))->render();

        return response()->json([
            'status' => true,
            'html'   => $html,
            'count'  => $recent_sale->count(),
        ]);
    }

    public function printPre_Order($id_print, $id_sale)
    {
        $lims_sale_data = Sale::find($id_sale);
        $lims_product_sale_data = Product_Sale::select('id', 'sale_id', 'product_id', 'variant_id', 'qty', 'total')->where('sale_id', $id_sale)->get();
        $lims_biller_data = Biller::select('name')->find($lims_sale_data->biller_id);

        $tabla = "\r\n" . "PRE-ORDEN" . "\r\n";
        $strdate = date("d/m/Y H:i");
        $tabla .= "Fecha:" . "\x1F \x1F" . $strdate . "\r\n";
        foreach ($lims_product_sale_data as $row) {
            $product_data = Product::select('name')->find($row->product_id);
            if ($row->variant_id) {
                $variant_data = Variant::select('name')->find($row->variant_id);
                $product_name = $product_data->name . ' [' . $variant_data->name . ']';
            } else {
                $product_name = $product_data->name;
            }

            $tabla .= "Producto:" . "\x1F \x1F" . $product_name . "\r\n";
            $tabla .= "Cantidad:" . "\x1F \x1F" . number_format($row->qty, 2, '.', '') . "\r\n";
        }
        $tabla .= "\r\n";
        $tabla .= "Nro Venta:" . "\x1F \x1F" . $lims_sale_data->reference_no . "\r\n";
        $tabla .= "Vendedor:" . "\x1F \x1F" . $lims_biller_data->name . "\r\n";
        $tabla .= "\r\n";
        $tabla .= "Nota:" . "\x1F \x1F" . $lims_sale_data->sale_note . "\r\n";
        $tabla .= "\r\n";
        $tabla .= "\r\n";
        $strprint = $tabla;

        $printer = PrinterConfig::select('id', 'printer')->find($id_print);
        if ($printer != null) {
            $printer_name = $printer->printer;
            //file_put_contents("order.txt", $strprint);
            //$file = fopen("order.txt", "w") or die("Unable to open file!");
            //fwrite($file, $strprint);
            //fclose($file);
            $filename = "order-" . date('d-m-Y') . ".txt";
            $file_path = public_path() . '/downloads/' . $filename;
            $file_url = url('/') . '/downloads/' . $filename;
            $file = fopen($file_path, "w");
            fwrite($file, $strprint);
            fclose($file);
            //$file = fopen("test.txt","r");
            /*try {
            $enlace=printer_open($printer_name);
            printer_set_option($enlace, PRINTER_MODE, "RAW");
            printer_write($enlace, $strprint);
            printer_close($enlace);
            return json_encode(true);
            }
            catch(Exception $e) {
            $arr['message'] = 'Mensaje: ' .$e->getMessage();
            return json_encode($arr);
            }*/
            try {

                ///$filer = fopen($file_path, "r") or die("Unable to open file!");
                //$data = fread($filer,filesize($file_path));
                //fclose($filer);
                //$printer_name = "//JCCM-17/".$printer_name;
                //copy($file_path, $printer_name);
                //exec("copy $file_path \\\\JCCM-17\\Virtual Print Test");
                /*$connector = new WindowsPrintConnector("smb://JCCM-17/".$printer_name);
                $printer_server = new Printer($connector);
                $printer_server->text("hello world");
                $printer_server->cut();
                $printer_server->close();*/
            } catch (Exception $e) {
                $arr['message'] = 'Mensaje: ' . $e->getMessage();
                return json_encode($arr);
            }
            /*try{
            $fp=pfsockopen("192.168.1.109",9100);
            fputs($fp,$strprint);
            fclose($fp);
            return json_encode(true);
            }catch (Exception $e) {
            $arr['message'] = 'Mensaje: ' .$e->getMessage();
            return json_encode($arr);
            }*/
        }
    }

    public function updateLote($id_sale, $id_pro, $id_warehouse, $qty)
    {
        $lote_list = ProductLote::select('id', 'qty', 'stock', 'name', 'expiration', 'status', 'low_date')->where([['idproduct', $id_pro], ['idwarehouse', $id_warehouse], ['status', '!=', 0]])->orderBy('expiration', 'ASC')->get();
        $id_lotes = [];
        $temp_stock = 0;
        foreach ($lote_list as $lote) {
            $temp_stock = $temp_stock + $lote->stock;
            $id_lotes[] = $lote;
            if ($temp_stock >= $qty) {
                if (sizeof($id_lotes) > 0) {
                    $desc = 0;
                    $total = 0;
                    foreach ($id_lotes as $lot) {
                        $desc = $desc + $lot->stock;
                        if ($qty >= $desc) {
                            $total = $total + $lot->stock;
                            $data['sale_id'] = $id_sale;
                            $data['lote_id'] = $lot->id;
                            $data['qty'] = $lot->stock;
                            $loteSale = LoteSale::create($data);
                            $this->updateStockLote($lot->id, 0, $lot);
                        } else {
                            $data['sale_id'] = $id_sale;
                            $data['lote_id'] = $lot->id;
                            $data['qty'] = $qty - $total;
                            $loteSale = LoteSale::create($data);
                            $stock = $lot->stock - ($qty - $total);
                            $this->updateStockLote($lot->id, $stock, $lot);
                        }
                    }
                } else {
                    $data['sale_id'] = $id_sale;
                    $data['lote_id'] = $lote->id;
                    $data['qty'] = $qty;
                    $loteSale = LoteSale::create($data);
                    $lote->stock = $lote->stock - $qty;
                    $lote->save();
                }
                break;
            }
        }
    }

    public function updateStockLote($id, $qty, $lote = null)
    {
        if (!$lote) {
            $lote = ProductLote::find($id);
        }
        if (!$lote) {
            return;
        }
        if ($qty == 0) {
            $lote->status = 0;
        } else {
            $lote->status = 2;
        }

        $lote->stock = $qty;
        $lote->save();
    }

    public function sendMail(Request $request)
    {
        $data = $request->all();
        $lims_sale_data = Sale::find($data['sale_id']);
        $lims_product_sale_data = Product_Sale::where('sale_id', $data['sale_id'])->get();
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);
        if ($lims_customer_data->email) {
            //collecting male data
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['reference_no'] = $lims_sale_data->reference_no;
            $mail_data['sale_status'] = $lims_sale_data->sale_status;
            $mail_data['payment_status'] = $lims_sale_data->payment_status;
            $mail_data['total_qty'] = $lims_sale_data->total_qty;
            $mail_data['total_price'] = $lims_sale_data->total_price;
            $mail_data['order_tax'] = $lims_sale_data->order_tax;
            $mail_data['order_tax_rate'] = $lims_sale_data->order_tax_rate;
            $mail_data['order_discount'] = $lims_sale_data->order_discount;
            $mail_data['shipping_cost'] = $lims_sale_data->shipping_cost;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_sale_data->paid_amount;

            foreach ($lims_product_sale_data as $key => $product_sale_data) {
                $lims_product_data = Product::find($product_sale_data->product_id);
                if ($product_sale_data->variant_id) {
                    $variant_data = Variant::select('name')->find($product_sale_data->variant_id);
                    $mail_data['products'][$key] = $lims_product_data->name . ' [' . $variant_data->name . ']';
                } else {
                    $mail_data['products'][$key] = $lims_product_data->name;
                }

                if ($lims_product_data->type == 'digital') {
                    $mail_data['file'][$key] = url('/public/product/files') . '/' . $lims_product_data->file;
                } else {
                    $mail_data['file'][$key] = '';
                }

                if ($product_sale_data->sale_unit_id) {
                    $lims_unit_data = Unit::find($product_sale_data->sale_unit_id);
                    $mail_data['unit'][$key] = $lims_unit_data->unit_code;
                } else {
                    $mail_data['unit'][$key] = '';
                }

                $mail_data['qty'][$key] = $product_sale_data->qty;
                $mail_data['total'][$key] = $product_sale_data->qty;
            }

            try {
                Mail::send('mail.sale_details', $mail_data, function ($message) use ($mail_data) {
                    $message->to($mail_data['email'])->subject('Sale Details');
                });
                $message = 'Mail sent successfully';
            } catch (\Exception $e) {
                $message = 'Please setup your <a href="setting/mail_setting">mail setting</a> to send mail.';
            }
        } else {
            $message = 'Customer doesnt have email!';
        }

        return redirect()->back()->with('message', $message);
    }

    public function paypalSuccess(Request $request)
    {
        $lims_sale_data = Sale::latest()->first();
        $lims_payment_data = Payment::latest()->first();
        $lims_product_sale_data = Product_Sale::where('sale_id', $lims_sale_data->id)->get();
        //$provider = new ExpressCheckout;
        $token = $request->token;
        $payerID = $request->PayerID;
        $paypal_data['items'] = [];
        foreach ($lims_product_sale_data as $key => $product_sale_data) {
            $lims_product_data = Product::find($product_sale_data->product_id);
            $paypal_data['items'][] = [
                'name' => $lims_product_data->name,
                'price' => ($product_sale_data->total / $product_sale_data->qty),
                'qty' => $product_sale_data->qty,
            ];
        }
        $paypal_data['items'][] = [
            'name' => 'order tax',
            'price' => $lims_sale_data->order_tax,
            'qty' => 1,
        ];
        $paypal_data['items'][] = [
            'name' => 'order discount',
            'price' => $lims_sale_data->order_discount * (-1),
            'qty' => 1,
        ];
        $paypal_data['items'][] = [
            'name' => 'shipping cost',
            'price' => $lims_sale_data->shipping_cost,
            'qty' => 1,
        ];
        if ($lims_sale_data->grand_total != $lims_sale_data->paid_amount) {
            $paypal_data['items'][] = [
                'name' => 'Due',
                'price' => ($lims_sale_data->grand_total - $lims_sale_data->paid_amount) * (-1),
                'qty' => 1,
            ];
        }

        $paypal_data['invoice_id'] = $lims_payment_data->payment_reference;
        $paypal_data['invoice_description'] = "Reference: {$paypal_data['invoice_id']}";
        $paypal_data['return_url'] = url('/sale/paypalSuccess');
        $paypal_data['cancel_url'] = url('/sale/create');

        $total = 0;
        foreach ($paypal_data['items'] as $item) {
            $total += $item['price'] * $item['qty'];
        }

        $paypal_data['total'] = $lims_sale_data->paid_amount;
        //$response = $provider->getExpressCheckoutDetails($token);
        //$response = $provider->doExpressCheckoutPayment($paypal_data, $token, $payerID);
        $response['payment_id'] = 0;
        $response['transaction_id'] = 0;
        $data['payment_id'] = $lims_payment_data->id;
        $data['transaction_id'] = $response['PAYMENTINFO_0_TRANSACTIONID'];
        PaymentWithPaypal::create($data);
        return redirect('sales')->with('message', 'Pago creado con éxito');
    }

    public function paypalPaymentSuccess(Request $request, $id)
    {
        $lims_payment_data = Payment::find($id);
        //$provider = new ExpressCheckout;
        $token = $request->token;
        $payerID = $request->PayerID;
        $paypal_data['items'] = [];
        $paypal_data['items'][] = [
            'name' => 'Paid Amount',
            'price' => $lims_payment_data->amount,
            'qty' => 1,
        ];
        $paypal_data['invoice_id'] = $lims_payment_data->payment_reference;
        $paypal_data['invoice_description'] = "Reference: {$paypal_data['invoice_id']}";
        $paypal_data['return_url'] = url('/sale/paypalPaymentSuccess');
        $paypal_data['cancel_url'] = url('/sale');

        $total = 0;
        foreach ($paypal_data['items'] as $item) {
            $total += $item['price'] * $item['qty'];
        }

        $paypal_data['total'] = $total;
        //$response = $provider->getExpressCheckoutDetails($token);
        //$response = $provider->doExpressCheckoutPayment($paypal_data, $token, $payerID);
        $data['payment_id'] = $lims_payment_data->id;
        //$data['transaction_id'] = $response['PAYMENTINFO_0_TRANSACTIONID'];
        $data['transaction_id'] = 0;
        PaymentWithPaypal::create($data);
        return redirect('sales')->with('message', 'Pago creado con éxito');
    }

    public function getProduct($id, $id_customer)
    {
        $lims_pos_setting_data = PosSetting::latest()->first();
        if ($lims_pos_setting_data->user_category) {
            $listCategories = UserCategory::where("user_id", Auth::user()->id)->pluck('category_id');
        }
        $lims_product_warehouse_data = Product_Warehouse::where([
            ['warehouse_id', $id],
            ['qty', '>', 0],
        ])->whereNull('variant_id')->get();
        $lims_product_with_variant_warehouse_data = Product_Warehouse::where([
            ['warehouse_id', $id],
            ['qty', '>', 0],
        ])->whereNotNull('variant_id')->get();

        // Inicializar customer_data con precio por defecto si no hay cliente
        if ($id_customer != null && $id_customer != '') {
            $customer_data = Customer::select('id', 'price_type')->find($id_customer);
        }
        
        // Si no hay cliente o no se encontró, usar precio por defecto (price_type = 0)
        if (!isset($customer_data) || $customer_data == null) {
            $customer_data = (object)['id' => null, 'price_type' => 0];
        }

        $product_code = [];
        $product_name = [];
        $product_qty = [];
        $product_data = [];
        $product_price = [];
        $product_tax = [];
        $product_unit = [];
        $product_type = [];
        $product_id = [];
        $product_list = [];
        $qty_list = [];
        //product without variant
        foreach ($lims_product_warehouse_data as $product_warehouse) {
            if ($lims_pos_setting_data->user_category) {
                $lims_product_data = Product::where('id', $product_warehouse->product_id)
                    ->whereIn('category_id', $listCategories)->first();
            } else {
                $lims_product_data = Product::find($product_warehouse->product_id);
            }
            if ($lims_product_data->type != 'insumo') {
                $product_qty[] = $product_warehouse->qty;
                $product_code[] = $lims_product_data->code;
                $product_name[] = $lims_product_data->name;
                $product_type[] = $lims_product_data->type;
                $product_id[] = $lims_product_data->id;
                $product_list[] = $lims_product_data->product_list;
                $qty_list[] = $lims_product_data->qty_list;
                $product_price[] = $this->getPriceByProduct($lims_product_data, null, $customer_data->price_type);
                $product_tax[] = $this->getTaxByProduct($lims_product_data);
                $product_unit[] = $this->getUnitByProduct($lims_product_data);
            }
        }
        //product with variant
        foreach ($lims_product_with_variant_warehouse_data as $product_warehouse) {
            if ($lims_pos_setting_data->user_category) {
                $lims_product_data = Product::where('id', $product_warehouse->product_id)
                    ->whereIn('category_id', $listCategories)->first();
            } else {
                $lims_product_data = Product::find($product_warehouse->product_id);
            }
            $lims_product_variant_data = ProductVariant::select('item_code', 'additional_price')->FindExactProduct($product_warehouse->product_id, $product_warehouse->variant_id)->first();
            if ($lims_product_data->type != 'insumo') {
                $product_qty[] = $product_warehouse->qty;
                $product_code[] = $lims_product_variant_data->item_code;
                $product_name[] = $lims_product_data->name;
                $product_type[] = $lims_product_data->type;
                $product_id[] = $lims_product_data->id;
                $product_list[] = $lims_product_data->product_list;
                $qty_list[] = $lims_product_data->qty_list;
                $product_price[] = $this->getPriceByProduct($lims_product_data, $lims_product_variant_data, $customer_data->price_type);
                $product_tax[] = $this->getTaxByProduct($lims_product_data);
                $product_unit[] = $this->getUnitByProduct($lims_product_data);
            }
        }
        //retrieve product with type of digital and combo
        if ($lims_pos_setting_data->user_category) {
            $lims_product_data = Product::whereNotIn('type', ['standard'])->where('is_active', true)
                ->whereIn('category_id', $listCategories)->get();
        } else {
            $lims_product_data = Product::whereNotIn('type', ['standard'])->where('is_active', true)->get();
        }
        foreach ($lims_product_data as $product) {
            if ($product->type != 'insumo') {
                $product_qty[] = $product->qty;
                $product_code[] = $product->code;
                $product_name[] = $product->name;
                $product_type[] = $product->type;
                $product_id[] = $product->id;
                $product_list[] = $product->product_list;
                $qty_list[] = $product->qty_list;
                $product_tax[] = $this->getTaxByProduct($product);
                $product_unit[] = $this->getUnitByProduct($product);

                switch ($customer_data->price_type) {
                    case 0:
                        $product_price[] = $product->price;
                        break;
                    case 1:
                        $product_price[] = $product->price_a;
                        break;
                    case 2:
                        $product_price[] = $product->price_b;
                        break;
                    case 3:
                        $product_price[] = $product->price_c;
                        break;
                    default:
                        $product_price[] = $product->price;
                }
            }
        }
        $product_data = [$product_code, $product_name, $product_qty, $product_type, $product_id, $product_list, $qty_list, $product_price, $product_tax, $product_unit];
        return $product_data;
    }

    public function searchProduct(Request $request)
    {
        $term = trim($request->input('term', ''));
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $data = $request->all();
        $lims_pos_setting_data = PosSetting::latest()->first();
        $cantDecimal = $lims_pos_setting_data->cant_decimal ?? 2;
        $modo_proforma = isset($data['modo_proforma']) && $data['modo_proforma'] == 'true';
        $warehouseId = $data['id_warehouse'] ?? null;
        $customerId = $data['id_customer'] ?? null;

        $listCategories = null;
        if ($lims_pos_setting_data && $lims_pos_setting_data->user_category) {
            $listCategories = UserCategory::where("user_id", Auth::user()->id)->pluck('category_id');
        }

        if ($customerId) {
            $customer_data = Customer::select('id', 'price_type')->find($customerId);
        }
        if (!isset($customer_data) || $customer_data == null) {
            $customer_data = (object)['id' => null, 'price_type' => 0];
        }

        // 1. Query standard products from Product_Warehouse
        $queryWarehouse = Product_Warehouse::select(
            'product_warehouse.qty',
            'product_warehouse.variant_id',
            'products.code',
            'products.name',
            'products.type',
            'products.id',
            'products.product_list',
            'products.qty_list',
            'products.tax_id',
            'products.tax_method',
            'products.is_variant',
            'products.unit_id',
            'products.sale_unit_id',
            'products.promotion',
            'products.promotion_price',
            'products.last_date',
            'products.price',
            'products.price_a',
            'products.price_b',
            'products.price_c',
            'products.is_active',
            'products.courtesy',
            'products.is_basicservice',
            'products.commission_percentage'
        )
            ->join('products', 'products.id', '=', 'product_warehouse.product_id')
            ->where('product_warehouse.warehouse_id', $warehouseId)
            ->when(!$modo_proforma, function($query) {
                return $query->where('product_warehouse.qty', '>', 0);
            })
            ->where('products.is_active', true)
            ->where('products.type', '=', 'standard')
            ->where(function ($query) use ($term) {
                $query->where('products.code', 'LIKE', "%{$term}%")
                    ->orWhere('products.name', 'LIKE', "%{$term}%")
                    ->orWhereExists(function ($sub) use ($term) {
                        $sub->select(DB::raw(1))
                            ->from('product_variants')
                            ->whereColumn('product_variants.product_id', 'products.id')
                            ->where('product_variants.item_code', 'LIKE', "%{$term}%");
                    });
            });

        if ($listCategories !== null) {
            $queryWarehouse->whereIn('products.category_id', $listCategories);
        }

        $standardProducts = $queryWarehouse->orderBy('products.name', 'ASC')
            ->limit(25)
            ->get();

        // 2. Query non-standard products (digital, combo, etc.)
        $queryOther = Product::select(
            'qty',
            DB::raw('NULL as variant_id'),
            'code',
            'name',
            'type',
            'id',
            'product_list',
            'qty_list',
            'tax_id',
            'tax_method',
            'is_variant',
            'unit_id',
            'sale_unit_id',
            'promotion',
            'promotion_price',
            'last_date',
            'price',
            'price_a',
            'price_b',
            'price_c',
            'is_active',
            'courtesy',
            'is_basicservice',
            'commission_percentage'
        )
            ->where('is_active', true)
            ->whereNotIn('type', ['insumo', 'standard'])
            ->where(function ($query) use ($term) {
                $query->where('code', 'LIKE', "%{$term}%")
                    ->orWhere('name', 'LIKE', "%{$term}%")
                    ->orWhereExists(function ($sub) use ($term) {
                        $sub->select(DB::raw(1))
                            ->from('product_variants')
                            ->whereColumn('product_variants.product_id', 'products.id')
                            ->where('product_variants.item_code', 'LIKE', "%{$term}%");
                    });
            });

        if ($listCategories !== null) {
            $queryOther->whereIn('category_id', $listCategories);
        }

        $otherProducts = $queryOther->orderBy('name', 'ASC')
            ->limit(25)
            ->get();

        // Combine and limit to 25 unique products
        $allProducts = $standardProducts->concat($otherProducts)->unique('id')->slice(0, 25)->values();

        if ($allProducts->isEmpty()) {
            return response()->json([]);
        }

        // 3. Batch load relations (Grouped queries, eliminate N+1)
        $productIds = $allProducts->pluck('id')->toArray();
        $taxIds = $allProducts->pluck('tax_id')->filter()->unique()->toArray();
        $unitIds = $allProducts->pluck('unit_id')->filter()->unique()->toArray();
        $saleUnitIds = $allProducts->pluck('sale_unit_id')->filter()->unique()->toArray();
        $allUnitIds = array_unique(array_merge($unitIds, $saleUnitIds));
        $variantProductIds = $allProducts->where('is_variant', true)->pluck('id')->toArray();

        $taxes = !empty($taxIds) ? Tax::whereIn('id', $taxIds)->get()->keyBy('id') : collect();
        $units = !empty($allUnitIds) ? Unit::where(function($q) use ($allUnitIds) {
            $q->whereIn('id', $allUnitIds)->orWhereIn('base_unit', $allUnitIds);
        })->get() : collect();
        $unitsById = $units->keyBy('id');

        $variantsByProduct = collect();
        if (!empty($variantProductIds)) {
            $variantsByProduct = ProductVariant::select('id', 'product_id', 'variant_id', 'item_code', 'additional_price')
                ->whereIn('product_id', $variantProductIds)
                ->get()
                ->groupBy('product_id');
        }

        $courtesiesByProduct = collect();
        $courtesyProductIds = $allProducts->where('courtesy', 'FALSE')->pluck('id')->toArray();
        if (!empty($courtesyProductIds)) {
            $courtesiesByProduct = ProductAssociated::join('products', 'product_associated.product_courtesy_id', 'products.id')
                ->select('products.*', 'product_associated.id AS id_asoc', 'product_associated.product_associated_id')
                ->whereIn('product_associated.product_associated_id', $courtesyProductIds)
                ->get()
                ->groupBy('product_associated_id');
        }

        $employeesList = null;
        $hasDigitalOrCombo = $allProducts->first(function($p) {
            return $p->type == 'digital' || ($p->type == 'combo' && $p->commission_percentage > 0);
        });
        if ($hasDigitalOrCombo) {
            $employeesList = Employee::select('id', 'name')
                ->where('is_active', true)
                ->where(function($q) {
                    $q->where('contract_type', 'COMISION_UNICA')
                        ->orWhere('contract_type', 'COMISION_POR_SERVICIOS');
                })->get();
        }

        // Batch pre-load combo digital child IDs to eliminate N+1 query inside loop
        $allComboChildIds = [];
        foreach ($allProducts as $prod) {
            if ($prod->type == 'combo' && $prod->commission_percentage > 0 && !empty($prod->product_list)) {
                $cIds = explode(',', $prod->product_list);
                foreach ($cIds as $cid) {
                    $cid = trim($cid);
                    if ($cid !== '') {
                        $allComboChildIds[] = $cid;
                    }
                }
            }
        }
        $digitalComboChildIds = !empty($allComboChildIds)
            ? Product::whereIn('id', array_unique($allComboChildIds))->where('type', 'digital')->pluck('id')->toArray()
            : [];
        $digitalComboChildIdsMap = array_flip($digitalComboChildIds);

        $todayDate = date('Y-m-d');
        $customerPriceType = $customer_data->price_type ?? 0;

        foreach ($allProducts as $p) {
            // Variant handling
            $productVariantData = null;
            $productVariantId = null;
            if ($p->is_variant && isset($variantsByProduct[$p->id])) {
                $productVariants = $variantsByProduct[$p->id];
                $matchingVariant = $productVariants->first(function($v) use ($term) {
                    return strcasecmp($v->item_code, $term) === 0;
                }) ?: $productVariants->first(function($v) use ($term) {
                    return stripos($v->item_code, $term) !== false;
                });

                if ($matchingVariant) {
                    $productVariantData = $matchingVariant;
                } elseif ($p->variant_id) {
                    $productVariantData = $productVariants->firstWhere('variant_id', $p->variant_id)
                        ?: $productVariants->firstWhere('id', $p->variant_id);
                }

                if (!$productVariantData) {
                    $productVariantData = $productVariants->first();
                }

                if ($productVariantData) {
                    $p->code = $productVariantData->item_code;
                    $productVariantId = $productVariantData->id ?? $productVariantData->variant_id;
                }
            }

            // Price calculation according to customer price_type and promotion
            $additionalPrice = $productVariantData ? (float)$productVariantData->additional_price : 0;
            if ($p->promotion && $todayDate <= $p->last_date) {
                $basePrice = (float)$p->promotion_price;
            } else {
                switch ($customerPriceType) {
                    case 1:
                        $basePrice = (float)($p->price_a ?: $p->price);
                        break;
                    case 2:
                        $basePrice = (float)($p->price_b ?: $p->price);
                        break;
                    case 3:
                        $basePrice = (float)($p->price_c ?: $p->price);
                        break;
                    case 0:
                    default:
                        $basePrice = (float)$p->price;
                        break;
                }
            }
            $calculatedPrice = $basePrice + $additionalPrice;
            $p->price_value = number_format($calculatedPrice, $cantDecimal, '.', '');

            // Tax handling
            $taxData = $p->tax_id && isset($taxes[$p->tax_id]) ? $taxes[$p->tax_id] : null;
            $taxRate = $taxData ? (float)$taxData->rate : 0;
            $taxName = $taxData ? $taxData->name : 'No Tax';
            $p->tax_value = $taxRate;

            // Unit handling
            $unitNameStr = 'n/a,';
            $unitOperatorStr = 'n/a,';
            $unitOperationValueStr = 'n/a,';
            if ($p->type == 'standard') {
                $pUnits = $units->filter(function($u) use ($p) {
                    return $u->base_unit == $p->unit_id || $u->id == $p->unit_id;
                });
                $unitNames = [];
                $unitOperators = [];
                $unitOperationValues = [];
                foreach ($pUnits as $unit) {
                    $unitBase = isset($unitsById[$unit->base_unit]) ? $unitsById[$unit->base_unit] : $unit;
                    if ($p->sale_unit_id == $unit->id) {
                        array_unshift($unitNames, $unit->unit_name);
                        array_unshift($unitOperators, $unit->operator);
                        array_unshift($unitOperationValues, $unit->operation_value);
                    } else {
                        $unitNames[] = $unitBase->unit_name;
                        $unitOperators[] = $unitBase->operator;
                        $unitOperationValues[] = $unitBase->operation_value;
                    }
                }
                if (!empty($unitNames)) {
                    $unitNameStr = implode(',', $unitNames) . ',';
                    $unitOperatorStr = implode(',', $unitOperators) . ',';
                    $unitOperationValueStr = implode(',', $unitOperationValues) . ',';
                }
            }
            $p->unit_value = $unitNameStr;

            // Courtesy handling
            $courtesyList = ($p->courtesy == "FALSE" && isset($courtesiesByProduct[$p->id]))
                ? $courtesiesByProduct[$p->id]
                : null;

            // Employee handling
            $empList = null;
            if ($p->type == "digital") {
                $empList = $employeesList;
            } elseif ($p->type == "combo" && $p->commission_percentage > 0 && !empty($p->product_list)) {
                $comboChildIds = explode(",", $p->product_list);
                $containsService = false;
                foreach ($comboChildIds as $cid) {
                    if (isset($digitalComboChildIdsMap[trim($cid)])) {
                        $containsService = true;
                        break;
                    }
                }
                if ($containsService) {
                    $empList = $employeesList;
                }
            }

            // Combo/finished product lists
            $productList = ($p->type == "combo" || $p->type == "producto_terminado") ? $p->product_list : [];
            $qtyList = ($p->type == "combo" || $p->type == "producto_terminado") ? $p->qty_list : [];

            // Precompute pos_data array (18 elements)
            $p->pos_data = [
                0 => $p->name,
                1 => $p->code,
                2 => $p->price_value,
                3 => $taxRate,
                4 => $taxName,
                5 => $p->tax_method,
                6 => $unitNameStr,
                7 => $unitOperatorStr,
                8 => $unitOperationValueStr,
                9 => $p->id,
                10 => $productVariantId,
                11 => $courtesyList,
                12 => $empList,
                13 => $p->is_basicservice,
                14 => $productList,
                15 => $qtyList,
                16 => $p->qty,
                17 => $p->type
            ];
        }

        return response()->json($allProducts);
    }

    public function productFinish_Stock($code, $warehouse_id)
    {
        $producto_data = Product::select('id', 'name', 'product_list', 'qty_list')->where([['code', $code], ['type', 'producto_terminado'], ['is_active', true]])->orwhere([['code', $code], ['type', 'combo'], ['is_active', true]])->first();
        $sold = false;
        $insumo = [];
        if ($producto_data != null) {
            $product_list = explode(",", $producto_data->product_list);
            $qty_list = explode(",", $producto_data->qty_list);

            foreach ($product_list as $key => $child_id) {
                $child_data = Product::select('id', 'code', 'name', 'qty', 'type')->find($child_id);
                $child_warehouse_data = Product_Warehouse::select('id', 'qty')->where([
                    ['product_id', $child_id],
                    ['warehouse_id', $warehouse_id],
                ])->first();

                if ($child_warehouse_data != null && $child_warehouse_data->qty < $qty_list[$key]) {
                    $sold = true;
                }
                if ($child_warehouse_data) {
                    $child_data->qty = $child_warehouse_data->qty;
                } else {
                    $child_data->qty = 0;
                }

                $insumo[] = $child_data;
            }
        }
        $product_data = [$sold, $insumo];
        return $product_data;
    }

    public function posSale()
    {
        $user = Auth::user();
        $permissions = is_array(session('permissions')) && count(session('permissions')) > 2 ? session('permissions') : [];
        if (empty($permissions) && $user && $user->role_id) {
            $permissions = \DB::table('permissions')
                ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_id', $user->role_id)
                ->pluck('name')
                ->toArray();
        }
        $hasPermission = ($user && $user->role_id <= 2) || in_array('sales-add', $permissions);

        if ($hasPermission) {
            $all_permission = !empty($permissions) ? $permissions : ['sales-add', 'sales-index'];
            $lims_pos_setting_data = PosSetting::latest()->first();
            $user = Auth::user();
            $sessionBillerId = session('pos_biller_id');

            if ($user->role_id > 2 && $user->biller_id) {
                // Usuarios no administrativos trabajan solo con su facturador asignado.
                $selectedBillerId = (int) $user->biller_id;
            } else {
                // Usuarios administrativos pueden continuar con el facturador elegido en apertura de caja.
                $selectedBillerId = $sessionBillerId ?: ($user->biller_id ?: optional($lims_pos_setting_data)->biller_id);
            }

            $biller_data = Biller::select('id', 'account_id', 'warehouse_id', 'customer_id')
                ->where('is_active', true)
                ->find($selectedBillerId);

            if (!$biller_data) {
                $biller_data = Biller::select('id', 'account_id', 'warehouse_id', 'customer_id')
                    ->where('is_active', true)
                    ->first();
            }

            $lims_account_data = null;
            if ($biller_data && $biller_data->account_id) {
                $lims_account_data = Account::select('id', 'name', 'account_no')->find($biller_data->account_id);
            }
            if (!$lims_account_data) {
                $lims_account_data = Account::select('id', 'name', 'account_no')->where('is_default', true)->first();
            }

            $account_data = $lims_account_data->name . " [" . $lims_account_data->account_no . "]";
            $lims_cashier_data = Cashier::select('id', 'end_date')->where([['account_id', $biller_data->account_id], ['is_active', true]])->first();
            if ($lims_cashier_data != null && $lims_cashier_data->end_date == null) {
                $lims_customer_group_all = CustomerGroup::select('id', 'name')->where('is_active', true)->get();
                $lims_warehouse_list = Warehouse::select('id', 'name')->where('is_active', true)->get();
                $lims_warehouse_selects = array();
                if (Auth::user()->biller_id) {
                    $warehouse_current_biller = Warehouse::find($biller_data->warehouse_id);
                    $lims_warehouse_filter = Biller_Warehouses::where('biller_id', $biller_data->id)->get();
                    foreach ($lims_warehouse_filter as $warehouse_select) {
                        if ($warehouse_current_biller->id != $warehouse_select->warehouse_id)
                            $lims_warehouse_selects[] = $warehouse_select->warehouse;
                    }
                    $lims_warehouse_selects[] = $warehouse_current_biller;
                }
                $lims_biller_list = Biller::select('id', 'name', 'company_name')->where('is_active', true)->get();
                $lims_tax_list = Tax::where('is_active', true)->get();
                $lims_customer_list = Customer::select('id', 'name', 'phone_number', 'is_credit', 'credit', 'deposit', 'expense')
                    ->where('is_active', true)
                    ->get();
                $lims_methodpay_list = MethodPayment::select('id', 'name')->where('cbx', true)->get();
                $lims_product_list = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->where('type', '!=', 'insumo')->whereNull('is_variant')->orderBy('id', 'asc')->get();
                foreach ($lims_product_list as $key => $product) {
                    $images = explode(",", $product->image);
                    $product->base_image = $images[0];
                    if ($product->type == 'insumo') {
                        unset($lims_product_list[$key]);
                    }
                }
                $lims_product_list_with_variant = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->whereNotNull('is_variant')->get();

                foreach ($lims_product_list_with_variant as $product) {
                    $images = explode(",", $product->image);
                    $product->base_image = $images[0];
                    $lims_product_variant_data = $product->variant()->orderBy('position')->get();
                    $main_name = $product->name;
                    $temp_arr = [];
                    foreach ($lims_product_variant_data as $key => $variant) {
                        $product->name = $main_name . ' [' . $variant->name . ']';
                        $product->code = $variant->pivot['item_code'];
                        $lims_product_list[] = clone ($product);
                    }
                }

                $product_number = count($lims_product_list);
                $lims_brand_list = Brand::select('id', 'title', 'image')->where('is_active', true)->get();
                if ($lims_pos_setting_data->user_category) {
                    $lims_category_list = Category::select('categories.id', 'categories.name', 'categories.image')
                        ->join('user_category', 'categories.id', '=', 'user_category.category_id')
                        ->where('user_category.user_id', '=', Auth::user()->id)
                        ->where('categories.is_active', '=', true)->get();
                } else {
                    $lims_category_list = Category::select('id', 'name', 'image')->where('is_active', true)->get();
                }
                if (Auth::user()->role_id > 2) {
                    $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')->where([
                        ['sale_status', 1],
                        ['user_id', Auth::id()],
                    ])->orderBy('id', 'desc')->take(20)->get();
                    $recent_draft = Sale::where([
                        ['sale_status', 3],
                        ['user_id', Auth::id()],
                    ])->orderBy('id', 'desc')->take(20)->get();
                } else {
                    $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')
                        ->where('sale_status', 1)->orderBy('id', 'desc')->take(20)->get();
                    $recent_draft = Sale::where('sale_status', 3)->orderBy('id', 'desc')->take(20)->get();
                }
                $lims_coupon_list = Coupon::where('is_active', true)->get();
                $flag = 0;

                $lista_documentos = SiatParametricaVario::where('tipo_clasificador', 'tipoDocumentoIdentidad')
                    ->select('codigo_clasificador', 'descripcion')
                    ->groupBy('codigo_clasificador', 'descripcion')
                    ->orderBy('codigo_clasificador', 'ASC')
                    ->get();
                $lista_metodo_pago = SiatParametricaVario::where('tipo_clasificador', 'tipoMetodoPago')
                    ->select('codigo_clasificador', 'descripcion')
                    ->groupBy('codigo_clasificador', 'descripcion')
                    ->orderBy('codigo_clasificador', 'ASC')
                    ->get();
                $customer_data = Customer::select("id", "name")->find($lims_pos_setting_data->customer_id);
                $lims_sucursal_all = SiatSucursal::where('estado', 1)->get();
                $siatConfigured = !empty(trim((string) ($lims_pos_setting_data->user_siat ?? '')))
                    && !empty(trim((string) ($lims_pos_setting_data->pass_siat ?? '')))
                    && !empty(trim((string) ($lims_pos_setting_data->url_siat ?? '')));
                
                if ($siatConfigured && (empty(session('token_siat')) || !session('auth_siat', false))) {
                    try {
                        $this->getToken();
                    } catch (\Throwable $e) {
                        // Silenciar error si el servicio SIAT está temporalmente inaccesible
                    }
                }
                $siatAuthenticated = (bool) session('auth_siat', false) && !empty(session('token_siat'));
                $hasSiat = $siatConfigured;
                return view('sale.pos', compact('all_permission', 'lims_customer_group_all', 'lims_warehouse_list', 'lims_product_list', 'product_number', 'lims_tax_list', 'lims_biller_list', 'lims_customer_list', 'lims_pos_setting_data', 'lims_brand_list', 'lims_category_list', 'recent_sale', 'recent_draft', 'lims_coupon_list', 'flag', 'lims_methodpay_list', 'biller_data', 'account_data', 'lista_documentos', 'lista_metodo_pago', 'customer_data', 'lims_sucursal_all', 'lims_warehouse_selects', 'hasSiat'));
            } else {
                if (Auth::user()->role_id > 2 && Auth::user()->biller) {
                    $lims_biller_list[] = Auth::user()->biller;
                } else {
                    $lims_biller_list = Biller::where('is_active', true)->get();
                }
                return view('sale.cashier_open', compact('lims_biller_list', 'lims_account_data', 'biller_data'));
            }
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    public function posSaleV2()
    {
        $role = Role::find(Auth::user()->role_id);
        if ($role->hasPermissionTo('sales-add')) {
            $all_permission = \DB::table('permissions')
                ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_id', Auth::user()->role_id)
                ->pluck('name')
                ->toArray();

            if (empty($all_permission)) {
                $all_permission[] = 'dummy text';
            }

            $lims_pos_setting_data = PosSetting::latest()->first();
            $user = Auth::user();
            $sessionBillerId = session('pos_biller_id');

            if ($user->role_id > 2 && $user->biller_id) {
                $selectedBillerId = (int) $user->biller_id;
            } else {
                $selectedBillerId = $sessionBillerId ?: ($user->biller_id ?: optional($lims_pos_setting_data)->biller_id);
            }

            $biller_data = Biller::select('id', 'account_id', 'warehouse_id', 'customer_id')
                ->where('is_active', true)
                ->find($selectedBillerId);

            if (!$biller_data) {
                $biller_data = Biller::select('id', 'account_id', 'warehouse_id', 'customer_id')
                    ->where('is_active', true)
                    ->first();
            }

            $lims_account_data = null;
            if ($biller_data && $biller_data->account_id) {
                $lims_account_data = Account::select('id', 'name', 'account_no')->find($biller_data->account_id);
            }
            if (!$lims_account_data) {
                $lims_account_data = Account::select('id', 'name', 'account_no')->where('is_default', true)->first();
            }

            $account_data = $lims_account_data->name . " [" . $lims_account_data->account_no . "]";
            $lims_cashier_data = Cashier::select('id', 'end_date')->where([['account_id', $biller_data->account_id], ['is_active', true]])->first();
            if ($lims_cashier_data != null && $lims_cashier_data->end_date == null) {
                $lims_customer_group_all = CustomerGroup::select('id', 'name')->where('is_active', true)->get();
                $lims_warehouse_list = Warehouse::select('id', 'name')->where('is_active', true)->get();
                $lims_warehouse_selects = array();
                if (Auth::user()->biller_id) {
                    $warehouse_current_biller = Warehouse::find($biller_data->warehouse_id);
                    $lims_warehouse_filter = Biller_Warehouses::where('biller_id', $biller_data->id)->get();
                    foreach ($lims_warehouse_filter as $warehouse_select) {
                        if ($warehouse_current_biller->id != $warehouse_select->warehouse_id)
                            $lims_warehouse_selects[] = $warehouse_select->warehouse;
                    }
                    $lims_warehouse_selects[] = $warehouse_current_biller;
                }
                $lims_biller_list = Biller::select('id', 'name', 'company_name')->where('is_active', true)->get();
                $lims_tax_list = Tax::where('is_active', true)->get();
                $lims_customer_list = Customer::select('id', 'name', 'phone_number', 'is_credit', 'credit', 'deposit', 'expense')
                    ->where('is_active', true)
                    ->get();
                $lims_methodpay_list = MethodPayment::select('id', 'name')->where('cbx', true)->get();
                $lims_product_list = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->where('type', '!=', 'insumo')->whereNull('is_variant')->orderBy('id', 'asc')->get();
                foreach ($lims_product_list as $key => $product) {
                    $images = explode(",", $product->image);
                    $product->base_image = $images[0];
                    if ($product->type == 'insumo') {
                        unset($lims_product_list[$key]);
                    }
                }
                $lims_product_list_with_variant = Product::select('id', 'name', 'code', 'image')->ActiveFeatured()->whereNotNull('is_variant')->get();

                foreach ($lims_product_list_with_variant as $product) {
                    $images = explode(",", $product->image);
                    $product->base_image = $images[0];
                    $lims_product_variant_data = $product->variant()->orderBy('position')->get();
                    $main_name = $product->name;
                    $temp_arr = [];
                    foreach ($lims_product_variant_data as $key => $variant) {
                        $product->name = $main_name . ' [' . $variant->name . ']';
                        $product->code = $variant->pivot['item_code'];
                        $lims_product_list[] = clone ($product);
                    }
                }

                $product_number = count($lims_product_list);
                $lims_brand_list = Brand::select('id', 'title', 'image')->where('is_active', true)->get();
                if ($lims_pos_setting_data->user_category) {
                    $lims_category_list = Category::select('categories.id', 'categories.name', 'categories.image')
                        ->join('user_category', 'categories.id', '=', 'user_category.category_id')
                        ->where('user_category.user_id', '=', Auth::user()->id)
                        ->where('categories.is_active', '=', true)->get();
                } else {
                    $lims_category_list = Category::select('id', 'name', 'image')->where('is_active', true)->get();
                }
                if (Auth::user()->role_id > 2) {
                    $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')->where([
                        ['sale_status', 1],
                        ['user_id', Auth::id()],
                    ])->orderBy('id', 'desc')->take(20)->get();
                    $recent_draft = Sale::where([
                        ['sale_status', 3],
                        ['user_id', Auth::id()],
                    ])->orderBy('id', 'desc')->take(20)->get();
                } else {
                    $recent_sale = Sale::select('id', 'reference_no', 'grand_total', 'customer_id', 'created_at')
                        ->where('sale_status', 1)->orderBy('id', 'desc')->take(20)->get();
                    $recent_draft = Sale::where('sale_status', 3)->orderBy('id', 'desc')->take(20)->get();
                }
                $lims_coupon_list = Coupon::where('is_active', true)->get();
                $flag = 0;

                $lista_documentos = SiatParametricaVario::where('tipo_clasificador', 'tipoDocumentoIdentidad')
                    ->select('codigo_clasificador', 'descripcion')
                    ->groupBy('codigo_clasificador', 'descripcion')
                    ->orderBy('codigo_clasificador', 'ASC')
                    ->get();
                $lista_metodo_pago = SiatParametricaVario::where('tipo_clasificador', 'tipoMetodoPago')
                    ->select('codigo_clasificador', 'descripcion')
                    ->groupBy('codigo_clasificador', 'descripcion')
                    ->orderBy('codigo_clasificador', 'ASC')
                    ->get();
                $customer_data = Customer::select("id", "name")->find($lims_pos_setting_data->customer_id);
                $lims_sucursal_all = SiatSucursal::where('estado', 1)->get();
                $siatConfigured = !empty(trim((string) ($lims_pos_setting_data->user_siat ?? '')))
                    && !empty(trim((string) ($lims_pos_setting_data->pass_siat ?? '')))
                    && !empty(trim((string) ($lims_pos_setting_data->url_siat ?? '')));
                
                if ($siatConfigured && (empty(session('token_siat')) || !session('auth_siat', false))) {
                    try {
                        $this->getToken();
                    } catch (\Throwable $e) {
                        // Silenciar error si el servicio SIAT está temporalmente inaccesible
                    }
                }
                $siatAuthenticated = (bool) session('auth_siat', false) && !empty(session('token_siat'));
                $hasSiat = $siatConfigured;
                return view('sale.pos_v2', compact('all_permission', 'lims_customer_group_all', 'lims_warehouse_list', 'lims_product_list', 'product_number', 'lims_tax_list', 'lims_biller_list', 'lims_customer_list', 'lims_pos_setting_data', 'lims_brand_list', 'lims_category_list', 'recent_sale', 'recent_draft', 'lims_coupon_list', 'flag', 'lims_methodpay_list', 'biller_data', 'account_data', 'lista_documentos', 'lista_metodo_pago', 'customer_data', 'lims_sucursal_all', 'lims_warehouse_selects', 'hasSiat'));
            } else {
                if (Auth::user()->role_id > 2 && Auth::user()->biller) {
                    $lims_biller_list[] = Auth::user()->biller;
                } else {
                    $lims_biller_list = Biller::where('is_active', true)->get();
                }
                session(['redirect_pos_route' => 'sale.pos-v2']);
                return view('sale.cashier_open', compact('lims_biller_list', 'lims_account_data', 'biller_data'));
            }
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    public function getProductByFilter($category_id, $brand_id)
    {
        $data = [];
        if (($category_id != 0) && ($brand_id != 0)) {
            $lims_product_list = \DB::table('products')
                ->join('categories', 'products.category_id', '=', 'categories.id')
                ->where([
                    ['products.is_active', true],
                    ['products.category_id', $category_id],
                    ['brand_id', $brand_id],
                    ['products.type', '!=', 'insumo'],
                ])->orWhere([
                        ['categories.parent_id', $category_id],
                        ['products.is_active', true],
                        ['brand_id', $brand_id],
                    ])->select('products.name', 'products.code', 'products.image')->orderBy('products.name', 'asc')->get();
        } elseif (($category_id != 0) && ($brand_id == 0)) {
            $lims_product_list = \DB::table('products')
                ->join('categories', 'products.category_id', '=', 'categories.id')
                ->where([
                    ['products.is_active', true],
                    ['products.category_id', $category_id],
                    ['products.type', '!=', 'insumo'],
                ])->orWhere([
                        ['categories.parent_id', $category_id],
                        ['products.is_active', true],
                    ])->select('products.id', 'products.name', 'products.code', 'products.image', 'products.is_variant')->orderBy('products.name', 'asc')->get();
        } elseif (($category_id == 0) && ($brand_id != 0)) {
            $lims_product_list = Product::where([
                ['brand_id', $brand_id],
                ['is_active', true],
                ['type', '!=', 'insumo'],
            ])
                ->select('products.id', 'products.name', 'products.code', 'products.image', 'products.is_variant')
                ->get();
        } else {
            $lims_product_list = Product::where([['is_active', true], ['type', '!=', 'insumo']])->orderBy('products.name', 'asc')->get();
        }

        $index = 0;
        foreach ($lims_product_list as $product) {
            if ($product->is_variant) {
                $lims_product_data = Product::select('id')->find($product->id);
                $lims_product_variant_data = $lims_product_data->variant()->orderBy('position')->get();
                foreach ($lims_product_variant_data as $key => $variant) {
                    $data['name'][$index] = $product->name . ' [' . $variant->name . ']';
                    $data['code'][$index] = $variant->pivot['item_code'];
                    $images = explode(",", $product->image);
                    $data['image'][$index] = $images[0];
                    $index++;
                }
            } else {
                $data['name'][$index] = $product->name;
                $data['code'][$index] = $product->code;
                $images = explode(",", $product->image);
                $data['image'][$index] = $images[0];
                $index++;
            }
        }
        return $data;
    }

    public function getFeatured()
    {
        $data = [];
        $lims_product_list = Product::where([
            ['is_active', true],
            ['featured', true],
            ['type', '!=', 'insumo'],
        ])->select('products.id', 'products.name', 'products.code', 'products.image', 'products.is_variant')
            ->orderBy('products.name', 'asc')->get();

        $index = 0;
        foreach ($lims_product_list as $product) {
            if ($product->is_variant) {
                $lims_product_data = Product::select('id')->find($product->id);
                $lims_product_variant_data = $lims_product_data->variant()->orderBy('position')->get();
                foreach ($lims_product_variant_data as $key => $variant) {
                    $data['name'][$index] = $product->name . ' [' . $variant->name . ']';
                    $data['code'][$index] = $variant->pivot['item_code'];
                    $images = explode(",", $product->image);
                    $data['image'][$index] = $images[0];
                    $index++;
                }
            } else {
                $data['name'][$index] = $product->name;
                $data['code'][$index] = $product->code;
                $images = explode(",", $product->image);
                $data['image'][$index] = $images[0];
                $index++;
            }
        }
        return $data;
    }

    public function getCustomerGroup($id)
    {
        if (!is_numeric($id)) {
            return 0;
        }
        $lims_customer_data = Customer::find($id);
        if (!$lims_customer_data || !$lims_customer_data->customer_group_id) {
            return 0;
        }

        $lims_customer_group_data = CustomerGroup::find($lims_customer_data->customer_group_id);
        return $lims_customer_group_data ? $lims_customer_group_data->percentage : 0;
    }

    public function limsProductSearch(Request $request)
    {
        $todayDate = date('Y-m-d');
        $product_code = explode(" ", $request['data'][0]);
        $customer_id = $request['data'][1];
        $product_variant_id = null;
        
        // Log::info('[limsProductSearch] Búsqueda de producto:', [
        //     'product_code' => $product_code[0],
        //     'customer_id' => $customer_id,
        //     'modo_proforma' => $request->input('modo_proforma', 'no enviado')
        // ]);
        
        // Inicializar customer_data con precio por defecto si no hay cliente
        if ($customer_id != null && $customer_id != '') {
            $customer_data = Customer::select('id', 'price_type')->find($customer_id);
        }
        
        // Si no hay cliente o no se encontró, usar precio por defecto (price_type = 0)
        if (!isset($customer_data) || $customer_data == null) {
            $customer_data = (object)['id' => null, 'price_type' => 0];
        }

        $lims_product_data = Product::where('code', $product_code[0])->where('is_active', true)->first();
        if (!$lims_product_data) {
            // Buscar por código de variante si no coincide con producto principal
            $lims_product_data = Product::join('product_variants', 'products.id', 'product_variants.product_id')
                ->select('products.*', 'product_variants.id as product_variant_id', 'product_variants.item_code', 'product_variants.additional_price')
                ->where('product_variants.item_code', $product_code[0])
                ->where('products.is_active', true)
                ->first();
            if ($lims_product_data) {
                $product_variant_id = $lims_product_data->product_variant_id;
            }
        }
        
        if (!$lims_product_data) {
            return null;
        }

        if ($lims_product_data->is_variant && !$product_variant_id) {
            $lims_product_data = Product::join('product_variants', 'products.id', 'product_variants.product_id')
                ->select('products.*', 'product_variants.id as product_variant_id', 'product_variants.item_code', 'product_variants.additional_price')
                ->where('product_variants.item_code', $product_code[0])->where('products.is_active', true)
                ->first();
            if ($lims_product_data == null) {
                return null;
            }
            $product_variant_id = isset($lims_product_data->product_variant_id) ? $lims_product_data->product_variant_id : null;
        }

        $product[] = $lims_product_data->name;
        if ($lims_product_data->is_variant) {
            $product[] = $lims_product_data->item_code;
            $lims_product_data->price += $lims_product_data->additional_price;
        } else {
            $product[] = $lims_product_data->code;
        }

        if ($lims_product_data->promotion && $todayDate <= $lims_product_data->last_date) {
            $product[] = $lims_product_data->promotion_price;
        } else {
            switch ($customer_data->price_type) {
                case 0:
                    $product[] = $lims_product_data->price;
                    break;
                case 1:
                    $product[] = $lims_product_data->price_a;
                    break;
                case 2:
                    $product[] = $lims_product_data->price_b;
                    break;
                case 3:
                    $product[] = $lims_product_data->price_c;
                    break;
                default:
                    $product[] = $lims_product_data->price;
            }
        }

        if ($lims_product_data->tax_id) {
            $lims_tax_data = Tax::find($lims_product_data->tax_id);
            $product[] = $lims_tax_data->rate;
            $product[] = $lims_tax_data->name;
        } else {
            $product[] = 0;
            $product[] = 'No Tax';
        }
        $product[] = $lims_product_data->tax_method;
        if ($lims_product_data->type == 'standard') {
            $units = Unit::where("base_unit", $lims_product_data->unit_id)
                ->orWhere('id', $lims_product_data->unit_id)
                ->get();
            $unit_name = array();
            $unit_operator = array();
            $unit_operation_value = array();
            foreach ($units as $unit) {
                $unitbase = Unit::find($unit->base_unit);
                if ($lims_product_data->sale_unit_id == $unit->id) {
                    array_unshift($unit_name, $unit->unit_name);
                    array_unshift($unit_operator, $unit->operator);
                    array_unshift($unit_operation_value, $unit->operation_value);
                } else {
                    $unit_name[] = $unitbase->unit_name;
                    $unit_operator[] = $unitbase->operator;
                    $unit_operation_value[] = $unitbase->operation_value;
                }
            }
            $product[] = implode(",", $unit_name) . ',';
            $product[] = implode(",", $unit_operator) . ',';
            $product[] = implode(",", $unit_operation_value) . ',';
        } else {
            $product[] = 'n/a' . ',';
            $product[] = 'n/a' . ',';
            $product[] = 'n/a' . ',';
        }
        $product[] = $lims_product_data->id;
        $product[] = $product_variant_id;
        if ($lims_product_data->courtesy == "FALSE") {
            $lims_product_data_courtesy = ProductAssociated::join('products', 'product_associated.product_courtesy_id', 'products.id')
                ->select('products.*', 'product_associated.id AS id_asoc')->where('product_associated.product_associated_id', $lims_product_data->id)->get();
            $product[] = $lims_product_data_courtesy;
        } else {
            $product[] = null;
        }
        if ($lims_product_data->type == "digital" || ($lims_product_data->type == "combo" && $lims_product_data->commission_percentage > 0)) {
            $lims_employees_list = Employee::select('id', 'name')->where([['is_active', true], ['contract_type', 'COMISION_UNICA']])->orWhere('contract_type', 'COMISION_POR_SERVICIOS')->get();
            if ($lims_product_data->type == "combo") {
                $product_list = explode(",", $lims_product_data->product_list);
                $containService = false;
                foreach ($product_list as $id) {
                    $pro = Product::select('id', 'type')->find($id);
                    if ($pro->type == "digital") {
                        $containService = true;
                    }
                }
                if ($containService) {
                    $product[] = $lims_employees_list;
                } else {
                    $product[] = null;
                }
            } else {
                $product[] = $lims_employees_list;
            }
        } else {
            $product[] = null;
        }
        $product[] = $lims_product_data->is_basicservice;
        if ($lims_product_data->type == "combo" || $lims_product_data->type == "producto_terminado") {
            $product[] = $lims_product_data->product_list;
            $product[] = $lims_product_data->qty_list;
        } else {
            $product[] = [];
            $product[] = [];
        }
        return $product;
    }

    public function getPriceByProduct($lims_product_data, $lims_product_variant_data, $customer)
    {
        $todayDate = date('Y-m-d');
        if ($lims_product_data->promotion && $todayDate <= $lims_product_data->last_date) {
            return $lims_product_data->promotion_price;
        } else {
            if ($lims_product_variant_data) {
                switch ($customer) {
                    case 0:
                        $lims_product_data->price += $lims_product_variant_data->additional_price;
                        break;
                    case 1:
                        $lims_product_data->price_a += $lims_product_variant_data->additional_price;
                        $lims_product_data->price = $lims_product_data->price_a;
                        break;
                    case 2:
                        $lims_product_data->price_b += $lims_product_variant_data->additional_price;
                        $lims_product_data->price = $lims_product_data->price_b;
                        break;
                    case 3:
                        $lims_product_data->price_c += $lims_product_variant_data->additional_price;
                        $lims_product_data->price = $lims_product_data->price_c;
                        break;
                    default:
                        $lims_product_data->price += $lims_product_variant_data->additional_price;
                        break;
                }
            } else {
                switch ($customer) {
                    case 0:
                        $lims_product_data->price;
                        break;
                    case 1:
                        $lims_product_data->price = $lims_product_data->price_a;
                        break;
                    case 2:
                        $lims_product_data->price = $lims_product_data->price_b;
                        break;
                    case 3:
                        $lims_product_data->price = $lims_product_data->price_c;
                        break;
                    default:
                        $lims_product_data->price;
                        break;
                }
            }
            return $lims_product_data->price;
        }
    }

    public function getTaxByProduct($lims_product_data)
    {
        $product = [];
        if ($lims_product_data->tax_id) {
            if (self::$taxesCache === null) {
                self::$taxesCache = Tax::all()->keyBy('id');
            }
            $lims_tax_data = self::$taxesCache->get($lims_product_data->tax_id);
            if (!$lims_tax_data) {
                $lims_tax_data = Tax::find($lims_product_data->tax_id);
            }
            if ($lims_tax_data) {
                array_push($product, $lims_tax_data->rate, $lims_tax_data->name);
            } else {
                array_push($product, 0, 'No Tax');
            }
        } else {
            array_push($product, 0, 'No Tax');
        }
        $product[] = $lims_product_data->tax_method;
        return $product;
    }

    public function getUnitByProduct($lims_product_data)
    {
        if ($lims_product_data->type == 'standard') {
            if (self::$unitsCache === null) {
                self::$unitsCache = Unit::all();
            }
            $unit_id = $lims_product_data->unit_id;
            $units = self::$unitsCache->filter(function ($unit) use ($unit_id) {
                return $unit->base_unit == $unit_id || $unit->id == $unit_id;
            });
            $unit_name = array();
            $unit_operator = array();
            $unit_operation_value = array();
            foreach ($units as $unit) {
                if ($lims_product_data->sale_unit_id == $unit->id) {
                    array_unshift($unit_name, $unit->unit_name);
                    array_unshift($unit_operator, $unit->operator);
                    array_unshift($unit_operation_value, $unit->operation_value);
                } else {
                    $unit_name[] = $unit->unit_name;
                    $unit_operator[] = $unit->operator;
                    $unit_operation_value[] = $unit->operation_value;
                }
            }
            return [implode(",", $unit_name) . ',', implode(",", $unit_operator) . ',', implode(",", $unit_operation_value) . ','];
        } else {
            return ['n/a' . ',', 'n/a' . ',', 'n/a' . ','];
        }
    }

    public function getGiftCard($id_customer)
    {
        $gift_card = GiftCard::where("is_active", true)->where('customer_id', $id_customer)->whereColumn('amount', '>', 'expense')->whereDate('expired_date', '>=', date("Y-m-d"))->get(['id', 'card_no', 'amount', 'expense']);
        return json_encode($gift_card);
    }

    public function productSaleData($id)
    {
        $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
        foreach ($lims_product_sale_data as $key => $product_sale_data) {
            $product = Product::find($product_sale_data->product_id);
            if ($product_sale_data->variant_id) {
                $lims_product_variant_data = ProductVariant::select('item_code')->FindExactProduct($product_sale_data->product_id, $product_sale_data->variant_id)->first();
                $product->code = $lims_product_variant_data->item_code;
            }
            $unit_data = Unit::find($product_sale_data->sale_unit_id);
            if ($unit_data) {
                $unit = $unit_data->unit_code;
            } else {
                $unit = '';
            }

            $details = [];
            if (!empty($product_sale_data->description)) {
                $details[] = $product_sale_data->description;
            }
            $details_text = count($details) ? ' - ' . implode(' | ', $details) : '';
            $product_sale[0][$key] = $product->name . ' [' . $product->code . ']' . $details_text;
            $product_sale[1][$key] = $product_sale_data->qty;
            $product_sale[2][$key] = $unit;
            $product_sale[3][$key] = $product_sale_data->tax;
            $product_sale[4][$key] = $product_sale_data->tax_rate;
            $product_sale[5][$key] = $product_sale_data->discount;
            $product_sale[6][$key] = $product_sale_data->total;
        }
        return $product_sale;
    }

    public function saleByCsv()
    {
        $role = Role::find(Auth::user()->role_id);
        if ($role->hasPermissionTo('sales-add')) {
            $lims_customer_list = Customer::where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::where('is_active', true)->get();
            $lims_biller_list = Biller::where('is_active', true)->get();
            $lims_tax_list = Tax::where('is_active', true)->get();

            return view('sale.import', compact('lims_customer_list', 'lims_warehouse_list', 'lims_biller_list', 'lims_tax_list'));
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    public function importSale(Request $request)
    {
        //get the file
        $upload = $request->file('file');
        $ext = pathinfo($upload->getClientOriginalName(), PATHINFO_EXTENSION);
        //checking if this is a CSV file
        if ($ext != 'csv') {
            return redirect()->back()->with('message', 'Please upload a CSV file');
        }

        $filePath = $upload->getRealPath();
        $file_handle = fopen($filePath, 'r');
        $i = 0;
        //validate the file
        while (!feof($file_handle)) {
            $current_line = fgetcsv($file_handle);
            if ($current_line && $i > 0) {
                $product_data[] = Product::where('code', $current_line[0])->first();
                if (!$product_data[$i - 1]) {
                    return redirect()->back()->with('message', 'Product does not exist!');
                }

                $unit[] = Unit::where('unit_code', $current_line[2])->first();
                if (!$unit[$i - 1] && $current_line[2] == 'n/a') {
                    $unit[$i - 1] = 'n/a';
                } elseif (!$unit[$i - 1]) {
                    return redirect()->back()->with('message', 'Sale unit does not exist!');
                }
                if (strtolower($current_line[5]) != "no tax") {
                    $tax[] = Tax::where('name', $current_line[5])->first();
                    if (!$tax[$i - 1]) {
                        return redirect()->back()->with('message', 'Tax name does not exist!');
                    }
                } else {
                    $tax[$i - 1]['rate'] = 0;
                }

                $qty[] = $current_line[1];
                $price[] = $current_line[3];
                $discount[] = $current_line[4];
            }
            $i++;
        }
        //return $unit;
        $last_ref = Sale::select('reference_no')->orderBy('id', 'desc')->first();
        if ($last_ref != null && !empty($last_ref->reference_no)) {
            $nros = explode("-", $last_ref->reference_no);
            $nro = isset($nros[1]) ? (int) ltrim($nros[1], "0") : 0;
            $nro++;
            $nro = str_pad($nro, 8, "0", STR_PAD_LEFT);
        } else {
            $nro = str_pad(1, 8, "0", STR_PAD_LEFT);
        }
        $data = $request->except('document');
        $data['reference_no'] = 'NVR' . $nro;
        $data['user_id'] = Auth::user()->id;
        $document = $request->document;
        if ($document) {
            $v = Validator::make(
                [
                    'extension' => strtolower($request->document->getClientOriginalExtension()),
                ],
                [
                    'extension' => 'in:jpg,jpeg,png,gif,pdf,csv,docx,xlsx,txt',
                ]
            );
            if ($v->fails()) {
                return redirect()->back()->withErrors($v->errors());
            }

            $ext = pathinfo($document->getClientOriginalName(), PATHINFO_EXTENSION);
            $documentName = $data['reference_no'] . '.' . $ext;
            $document->move('public/documents/sale', $documentName);
            $data['document'] = $documentName;
        }
        $item = 0;
        $grand_total = $data['shipping_cost'];
        Sale::create($data);
        $lims_sale_data = Sale::latest()->first();
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);

        foreach ($product_data as $key => $product) {
            if ($product['tax_method'] == 1) {
                $net_unit_price = $price[$key] - $discount[$key];
                $product_tax = $net_unit_price * ($tax[$key]['rate'] / 100) * $qty[$key];
                $total = ($net_unit_price * $qty[$key]) + $product_tax;
            } elseif ($product['tax_method'] == 2) {
                $net_unit_price = (100 / (100 + $tax[$key]['rate'])) * ($price[$key] - $discount[$key]);
                $product_tax = ($price[$key] - $discount[$key] - $net_unit_price) * $qty[$key];
                $total = ($price[$key] - $discount[$key]) * $qty[$key];
            }
            if ($data['sale_status'] == 1 && $unit[$key] != 'n/a') {
                $sale_unit_id = $unit[$key]['id'];
                if ($unit[$key]['operator'] == '*') {
                    $quantity = $qty[$key] * $unit[$key]['operation_value'];
                } elseif ($unit[$key]['operator'] == '/') {
                    $quantity = $qty[$key] / $unit[$key]['operation_value'];
                }

                $product['qty'] -= $quantity;
                $product_warehouse = Product_Warehouse::where([
                    ['product_id', $product['id']],
                    ['warehouse_id', $data['warehouse_id']],
                ])->first();
                $product_warehouse->qty -= $quantity;
                $product->save();
                $product_warehouse->save();
            } else {
                $sale_unit_id = 0;
            }

            //collecting mail data
            $mail_data['products'][$key] = $product['name'];
            if ($product['type'] == 'digital') {
                $mail_data['file'][$key] = url('/public/product/files') . '/' . $product['file'];
            } else {
                $mail_data['file'][$key] = '';
            }

            if ($sale_unit_id) {
                $mail_data['unit'][$key] = $unit[$key]['unit_code'];
            } else {
                $mail_data['unit'][$key] = '';
            }

            $product_sale = new Product_Sale();
            $product_sale->sale_id = $lims_sale_data->id;
            $product_sale->product_id = $product['id'];
            $product_sale->qty = $mail_data['qty'][$key] = $qty[$key];
            $product_sale->sale_unit_id = $sale_unit_id;
            $product_sale->net_unit_price = number_format((float) $net_unit_price, 2, '.', '');
            $product_sale->discount = $discount[$key] * $qty[$key];
            $product_sale->tax_rate = $tax[$key]['rate'];
            $product_sale->tax = number_format((float) $product_tax, 2, '.', '');
            $product_sale->total = $mail_data['total'][$key] = number_format((float) $total, 2, '.', '');
            $product_sale->save();
            $lims_sale_data->total_qty += $qty[$key];
            $lims_sale_data->total_discount += $discount[$key] * $qty[$key];
            $lims_sale_data->total_tax += number_format((float) $product_tax, 2, '.', '');
            $lims_sale_data->total_price += number_format((float) $total, 2, '.', '');
        }
        $lims_sale_data->item = $key + 1;
        $lims_sale_data->order_tax = ($lims_sale_data->total_price - $lims_sale_data->order_discount) * ($data['order_tax_rate'] / 100);
        $lims_sale_data->grand_total = ($lims_sale_data->total_price + $lims_sale_data->order_tax + $lims_sale_data->shipping_cost) - $lims_sale_data->order_discount;
        $lims_sale_data->save();
        $message = 'Sale imported successfully';
        if ($lims_customer_data->email) {
            //collecting male data
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['reference_no'] = $lims_sale_data->reference_no;
            $mail_data['sale_status'] = $lims_sale_data->sale_status;
            $mail_data['payment_status'] = $lims_sale_data->payment_status;
            $mail_data['total_qty'] = $lims_sale_data->total_qty;
            $mail_data['total_price'] = $lims_sale_data->total_price;
            $mail_data['order_tax'] = $lims_sale_data->order_tax;
            $mail_data['order_tax_rate'] = $lims_sale_data->order_tax_rate;
            $mail_data['order_discount'] = $lims_sale_data->order_discount;
            $mail_data['shipping_cost'] = $lims_sale_data->shipping_cost;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_sale_data->paid_amount;
            if ($mail_data['email']) {
                try {
                    Mail::send('mail.sale_details', $mail_data, function ($message) use ($mail_data) {
                        $message->to($mail_data['email'])->subject('Sale Details');
                    });
                } catch (\Exception $e) {
                    $message = 'Sale imported successfully. Please setup your <a href="setting/mail_setting">mail setting</a> to send mail.';
                }
            }
        }
        return redirect('sales')->with('message', $message);
    }

    public function createSale($id)
    {
        $role = Role::find(Auth::user()->role_id);
        if ($role->hasPermissionTo('sales-edit')) {
            $lims_biller_list = Biller::where('is_active', true)->get();
            $lims_customer_list = Customer::where('is_active', true)->get();
            $lims_customer_group_all = CustomerGroup::where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::where('is_active', true)->get();
            $lims_tax_list = Tax::where('is_active', true)->get();
            $lims_sale_data = Sale::find($id);
            $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
            $lims_product_list = Product::where([
                ['featured', 1],
                ['is_active', true],
            ])->get();
            foreach ($lims_product_list as $key => $product) {
                $images = explode(",", $product->image);
                $product->base_image = $images[0];
            }
            $product_number = count($lims_product_list);
            $lims_pos_setting_data = PosSetting::latest()->first();
            $lims_brand_list = Brand::where('is_active', true)->get();
            $lims_category_list = Category::where('is_active', true)->get();
            $lims_coupon_list = Coupon::where('is_active', true)->get();

            return view('sale.create_sale', compact('lims_biller_list', 'lims_customer_list', 'lims_warehouse_list', 'lims_tax_list', 'lims_sale_data', 'lims_product_sale_data', 'lims_pos_setting_data', 'lims_brand_list', 'lims_category_list', 'lims_coupon_list', 'lims_product_list', 'product_number', 'lims_customer_group_all'));
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    public function edit($id)
    {
        $role = Role::find(Auth::user()->role_id);
        if ($role->hasPermissionTo('sales-edit')) {
            $lims_customer_list = Customer::where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::where('is_active', true)->get();
            $lims_biller_list = Biller::where('is_active', true)->get();
            $lims_tax_list = Tax::where('is_active', true)->get();
            $lims_sale_data = Sale::find($id);
            $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
            $lims_employees_list = Employee::select('id', 'name')->where([['is_active', true], ['contract_type', 'COMISION_UNICA']])->orWhere('contract_type', 'COMISION_POR_SERVICIOS')->get();
            $lims_product_list_courtesy = ProductAssociated::join('products', 'product_associated.product_courtesy_id', 'products.id')->select('products.*', 'product_associated.id AS id_asoc')->groupBy('products.id')->get();
            return view('sale.edit', compact('lims_customer_list', 'lims_warehouse_list', 'lims_biller_list', 'lims_tax_list', 'lims_sale_data', 'lims_product_sale_data', 'lims_employees_list', 'lims_product_list_courtesy'));
        } else {
            return redirect()->back()->with('not_permitted', 'Sorry! You are not allowed to access this module');
        }
    }

    public function update(Request $request, $id)
    {
        $data = $request->except('document');
        //return dd($data);
        $document = $request->document;
        if ($document) {
            $v = Validator::make(
                [
                    'extension' => strtolower($request->document->getClientOriginalExtension()),
                ],
                [
                    'extension' => 'in:jpg,jpeg,png,gif,pdf,csv,docx,xlsx,txt',
                ]
            );
            if ($v->fails()) {
                return redirect()->back()->withErrors($v->errors());
            }

            $documentName = $document->getClientOriginalName();
            $document->move('public/sale/documents', $documentName);
            $data['document'] = $documentName;
        }
        $balance = $data['grand_total'] - $data['paid_amount'];
        if ($balance < 0 || $balance > 0) {
            $data['payment_status'] = 2;
        } else {
            $data['payment_status'] = 4;
        }

        $lims_sale_data = Sale::find($id);
        $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
        $product_id = $data['product_id'];
        $product_code = $data['product_code'];
        $product_variant_id = $data['product_variant_id'];
        $qty = $data['qty'];
        $sale_unit = $data['sale_unit'];
        $net_unit_price = $data['net_unit_price'];
        $discount = $data['discount'];
        $tax_rate = $data['tax_rate'];
        $tax = $data['tax'];
        $total = $data['subtotal'];
        $employee = $data['employee'];
        $old_product_id = [];
        $old_employee_id = [];
        $product_sale = [];
        $saledate_id = [];
        foreach ($lims_product_sale_data as $key => $product_sale_data) {
            $old_product_id[] = $product_sale_data->product_id;
            $old_product_variant_id[] = null;
            $saledate_id[] = $product_sale_data->id;
            $old_employee_id[] = $product_sale_data->employee_id;
            $lims_product_data = Product::find($product_sale_data->product_id);

            if (
                ($lims_sale_data->sale_status == 1 || $data['sale_status'] == 4) && ($lims_product_data->type == 'combo' ||
                    $lims_product_data->type == 'producto_terminado')
            ) {
                $product_list = explode(",", $lims_product_data->product_list);
                $qty_list = explode(",", $lims_product_data->qty_list);

                foreach ($product_list as $index => $child_id) {
                    $child_data = Product::find($child_id);
                    if ($child_data->unit_id != 0 && $child_data->type != 'digital') {
                        $child_warehouse_data = Product_Warehouse::where([
                            ['product_id', $child_id],
                            ['warehouse_id', $lims_sale_data->warehouse_id],
                        ])->first();

                        $child_data->qty += $product_sale_data->qty * $qty_list[$index];
                        $child_warehouse_data->qty += $product_sale_data->qty * $qty_list[$index];
                        $child_data->save();
                        $child_warehouse_data->save();
                    }
                }
            } elseif (($lims_sale_data->sale_status == 1) && ($product_sale_data->sale_unit_id != 0)) {
                $old_product_qty = $product_sale_data->qty;
                $lims_sale_unit_data = Unit::find($product_sale_data->sale_unit_id);
                /* Anulado por cambios en conversiones de fraccionamiento
                if ($lims_sale_unit_data->operator == '*')
                $old_product_qty = $old_product_qty * $lims_sale_unit_data->operation_value;
                else
                $old_product_qty = $old_product_qty / $lims_sale_unit_data->operation_value;
                */
                $old_product_qty = $old_product_qty * 1;
                if ($product_sale_data->variant_id) {
                    $lims_product_variant_data = ProductVariant::select('id', 'qty')->FindExactProduct($product_sale_data->product_id, $product_sale_data->variant_id)->first();
                    $lims_product_warehouse_data = Product_Warehouse::FindProductWithVariant($product_sale_data->product_id, $product_sale_data->variant_id, $lims_sale_data->warehouse_id)
                        ->first();
                    $old_product_variant_id[$key] = $lims_product_variant_data->id;
                    $lims_product_variant_data->qty += $old_product_qty;
                    $lims_product_variant_data->save();
                } else {
                    $lims_product_warehouse_data = Product_Warehouse::FindProductWithoutVariant($product_sale_data->product_id, $lims_sale_data->warehouse_id)
                        ->first();
                }

                $lims_product_data->qty += $old_product_qty;
                $lims_product_warehouse_data->qty += $old_product_qty;
                $lims_product_data->save();
                $lims_product_warehouse_data->save();
            }
            if ($product_sale_data->variant_id && !(in_array($old_product_variant_id[$key], $product_variant_id))) {
                $product_sale_data->delete();
            } elseif (!(in_array($old_product_id[$key], $product_id))) {
                $product_sale_data->delete();
            }
        }
        foreach ($product_id as $key => $pro_id) {
            $lims_product_data = Product::find($pro_id);
            $product_sale['variant_id'] = null;
            if (
                ($lims_product_data->type == 'combo' || $lims_product_data->type == 'producto_terminado')
                && $data['sale_status'] == 1
            ) {
                $product_list = explode(",", $lims_product_data->product_list);
                $qty_list = explode(",", $lims_product_data->qty_list);
                /** Start  Update Stock Product */
                foreach ($product_list as $index => $child_id) {
                    $child_data = Product::find($child_id);
                    if ($child_data->unit_id != 0 && $child_data->type != 'digital') {
                        $child_warehouse_data = Product_Warehouse::where([
                            ['product_id', $child_id],
                            ['warehouse_id', $data['warehouse_id']],
                        ])->first();

                        $child_data->qty -= $qty[$key] * $qty_list[$index];
                        $child_warehouse_data->qty -= $qty[$key] * $qty_list[$index];

                        $child_data->save();
                        $child_warehouse_data->save();
                    }
                }
                /** End  Update Stock Product */
            }
            if ($sale_unit[$key] != 'n/a') {
                $lims_sale_unit_data = Unit::where('unit_name', $sale_unit[$key])->first();
                $sale_unit_id = $lims_sale_unit_data->id;
                if ($data['sale_status'] == 1) {
                    $new_product_qty = $qty[$key];
                    /* Anulado por cambios en conversiones de fraccionamiento
                    if ($lims_sale_unit_data->operator == '*') {
                    $new_product_qty = $new_product_qty * $lims_sale_unit_data->operation_value;
                    } else {
                    $new_product_qty = $new_product_qty / $lims_sale_unit_data->operation_value;
                    }*/
                    $new_product_qty = $new_product_qty * 1;
                    if ($lims_product_data->is_variant) {
                        $lims_product_variant_data = ProductVariant::select('id', 'variant_id', 'qty')->FindExactProductWithCode($pro_id, $product_code[$key])->first();
                        $lims_product_warehouse_data = Product_Warehouse::FindProductWithVariant($pro_id, $lims_product_variant_data->variant_id, $data['warehouse_id'])
                            ->first();

                        $product_sale['variant_id'] = $lims_product_variant_data->variant_id;
                        $lims_product_variant_data->qty -= $new_product_qty;
                        $lims_product_variant_data->save();
                    } else {
                        $lims_product_warehouse_data = Product_Warehouse::FindProductWithoutVariant($pro_id, $data['warehouse_id'])
                            ->first();
                    }
                    $lims_product_data->qty -= $new_product_qty;
                    $lims_product_warehouse_data->qty -= $new_product_qty;
                    $lims_product_data->save();
                    $lims_product_warehouse_data->save();
                }
            } else {
                $sale_unit_id = 0;
            }

            //collecting mail data
            if ($product_sale['variant_id']) {
                $variant_data = Variant::select('name')->find($product_sale['variant_id']);
                $mail_data['products'][$key] = $lims_product_data->name . ' [' . $variant_data->name . ']';
            } else {
                $mail_data['products'][$key] = $lims_product_data->name;
            }

            if ($lims_product_data->type == 'digital') {
                $mail_data['file'][$key] = url('/public/product/files') . '/' . $lims_product_data->file;
            } else {
                $mail_data['file'][$key] = '';
            }

            if ($sale_unit_id) {
                $mail_data['unit'][$key] = $lims_sale_unit_data->unit_code;
            } else {
                $mail_data['unit'][$key] = '';
            }

            $product_sale['sale_id'] = $id;
            $product_sale['product_id'] = $pro_id;
            $product_sale['category_id'] = $lims_product_data->category_id;
            $product_sale['qty'] = $mail_data['qty'][$key] = $qty[$key];
            $product_sale['sale_unit_id'] = $sale_unit_id;
            $product_sale['net_unit_price'] = $net_unit_price[$key];
            $product_sale['discount'] = $discount[$key];
            $product_sale['tax_rate'] = $tax_rate[$key];
            $product_sale['tax'] = $tax[$key];
            $product_sale['total'] = $mail_data['total'][$key] = $total[$key];
            // Redondear valores monetarios del detalle a 2 decimales antes de guardar/actualizar
            $product_sale['net_unit_price'] = number_format((float) $product_sale['net_unit_price'], 2, '.', '');
            $product_sale['discount'] = number_format((float) $product_sale['discount'], 2, '.', '');
            $product_sale['tax'] = number_format((float) $product_sale['tax'], 2, '.', '');
            $product_sale['total'] = number_format((float) $product_sale['total'], 2, '.', '');
            if ($employee[$key] == null || $employee[$key] == 0) {
                $product_sale['employee_id'] = $old_employee_id[$key];
            } else {
                $product_sale['employee_id'] = $employee[$key];
            }

            if ($product_sale['variant_id'] && in_array($product_variant_id[$key], $old_product_variant_id)) {
                Product_Sale::where([
                    ['product_id', $pro_id],
                    ['variant_id', $product_sale['variant_id']],
                    ['sale_id', $id],
                ])->update($product_sale);
            } elseif ($product_sale['variant_id'] === null && (in_array($pro_id, $old_product_id)) && ($employee[$key] == 0 && $old_employee_id[$key] == 0)) {
                Product_Sale::where([
                    ['sale_id', $id],
                    ['product_id', $pro_id],
                ])->update($product_sale);
            } elseif ($employee[$key] != null || $employee[$key] != 0) {
                Product_Sale::find($saledate_id[$key])->update($product_sale);
            } else {
                Product_Sale::create($product_sale);
            }
        }
        // Normalizar/Redondear montos a 2 decimales antes de actualizar la venta
        $round_keys = ['total_price', 'order_tax', 'order_discount', 'shipping_cost', 'grand_total', 'paid_amount'];
        foreach ($round_keys as $k) {
            if (isset($data[$k])) {
                $data[$k] = number_format((float) $data[$k], 2, '.', '');
            }
        }
        $lims_sale_data->update($data);
        $lims_customer_data = Customer::find($data['customer_id']);
        $message = 'Venta actualizada con éxito';
        //collecting mail data
        if ($lims_customer_data->email) {
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['reference_no'] = $lims_sale_data->reference_no;
            $mail_data['sale_status'] = $lims_sale_data->sale_status;
            $mail_data['payment_status'] = $lims_sale_data->payment_status;
            $mail_data['total_qty'] = $lims_sale_data->total_qty;
            $mail_data['total_price'] = $lims_sale_data->total_price;
            $mail_data['order_tax'] = $lims_sale_data->order_tax;
            $mail_data['order_tax_rate'] = $lims_sale_data->order_tax_rate;
            $mail_data['order_discount'] = $lims_sale_data->order_discount;
            $mail_data['shipping_cost'] = $lims_sale_data->shipping_cost;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_sale_data->paid_amount;
            if ($mail_data['email']) {
                try {
                    Mail::send('mail.sale_details', $mail_data, function ($message) use ($mail_data) {
                        $message->to($mail_data['email'])->subject('Sale Details');
                    });
                } catch (\Exception $e) {
                    $message = 'Venta actualizada con éxito. Por favor configure su <a href="setting/mail_setting">Configuración de correo</a> para enviar correos.';
                }
            }
        }

        return redirect('sales')->with('message', $message);
    }

    public function genInvoice($id)
    {
        $lims_sale_data = Sale::find($id);
        $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
        $lims_biller_data = Biller::find($lims_sale_data->biller_id);
        $lims_warehouse_data = Warehouse::find($lims_sale_data->warehouse_id);
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);
        $lims_payment_data = Payment::where('sale_id', $id)->get();
        $lims_pos_setting_data = PosSetting::latest()->first();
        $formato_fecha = GeneralSetting::currentDateFormat();
        $lims_sale_data->setAttribute('formato_fecha', "$formato_fecha H:i:s");

        $numberToWords = new NumberToWords();
        if (\App::getLocale() == 'ar' || \App::getLocale() == 'hi' || \App::getLocale() == 'vi' || \App::getLocale() == 'en-gb') {
            $numberTransformer = $numberToWords->getNumberTransformer('en');
        } else {
            $numberTransformer = $numberToWords->getNumberTransformer(\App::getLocale());
        }

        $cadenaCentavos = $this->obtenerParteDecimalLiteral($lims_sale_data->grand_total);

        $numberInWords = $numberTransformer->toWords($lims_sale_data->grand_total);
        if ($lims_pos_setting_data->type_print == 2) {
            return view('sale.invoice', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
        } else if ($lims_pos_setting_data->type_print == 3) {
            return view('sale.invoicemiddle', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
        } else if ($lims_pos_setting_data->type_print == 4) {
            //return view('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords'));
            view()->share('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
            $pdf = Pdf::loadView('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
            $pdf->setPaper("a4", 'portrait');
            return $pdf->stream("venta_" . $lims_sale_data->reference_no . ".pdf", array("Attachment" => false));
        } else if ($lims_pos_setting_data->type_print == 5) {
            //return view('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords'));
            view()->share('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
            $pdf = Pdf::loadView('sale.invoicemiddlev2', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
            $pdf->setPaper("letter", 'portrait');
            return $pdf->stream("venta_" . $lims_sale_data->reference_no . ".pdf", array("Attachment" => false));
        } else if ($lims_pos_setting_data->type_print == 7) {
            // impresora de 80mm            
            $pdf = Pdf::loadView('sale.invoice80mm', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
            $cantItems = $lims_product_sale_data->count();
            $largo = (350 + ($cantItems * 55));
            $customPaper = array(0, 0, 280, $largo);
            $pdf->setPaper($customPaper, 'portrait');
            return $pdf->stream("invoice_" . $lims_sale_data->reference_no . ".pdf", array("Attachment" => false));
        } else {
            return view('sale.invoice', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos'));
        }
    }

    public function genInvoicePreview($id)
    {
        $lims_sale_data = Sale::findOrFail($id);
        $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
        $lims_biller_data = Biller::find($lims_sale_data->biller_id);
        $lims_warehouse_data = Warehouse::find($lims_sale_data->warehouse_id);
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);
        $lims_payment_data = Payment::where('sale_id', $id)->get();
        $lims_pos_setting_data = PosSetting::latest()->first();
        $formato_fecha = GeneralSetting::currentDateFormat();
        $lims_sale_data->setAttribute('formato_fecha', "$formato_fecha H:i:s");

        $numberToWords = new NumberToWords();
        if (\App::getLocale() == 'ar' || \App::getLocale() == 'hi' || \App::getLocale() == 'vi' || \App::getLocale() == 'en-gb') {
            $numberTransformer = $numberToWords->getNumberTransformer('en');
        } else {
            $numberTransformer = $numberToWords->getNumberTransformer(\App::getLocale());
        }

        $cadenaCentavos = $this->obtenerParteDecimalLiteral($lims_sale_data->grand_total);
        $numberInWords = $numberTransformer->toWords($lims_sale_data->grand_total);
        $is_preview_mode = true;

        if ($lims_pos_setting_data && $lims_pos_setting_data->type_print == 3) {
            return view('sale.invoicemiddle', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos', 'is_preview_mode'));
        }

        return view('sale.invoice', compact('lims_sale_data', 'lims_product_sale_data', 'lims_biller_data', 'lims_warehouse_data', 'lims_customer_data', 'lims_payment_data', 'numberInWords', 'cadenaCentavos', 'is_preview_mode'));
    }

    public function addPayment(Request $request)
    {
        $data = $request->all();
        if (!$data['amount']) {
            $data['amount'] = 0.00;
        }

        $lims_sale_data = Sale::find($data['sale_id']);
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);
        $lims_sale_data->paid_amount += $data['amount'];
        $balance = $lims_sale_data->grand_total - $lims_sale_data->paid_amount;
        if ($balance > 0 || $balance < 0) {
            $lims_sale_data->payment_status = 2;
        } elseif ($balance == 0) {
            $lims_sale_data->payment_status = 4;
        }

        $lims_sale_data->save();

        if ($data['paid_by_id'] == 1) {
            $paying_method = 'Efectivo';
        } elseif ($data['paid_by_id'] == 3) {
            $paying_method = 'Tarjeta_Regalo';
        } elseif ($data['paid_by_id'] == 4) {
            $paying_method = 'Tarjeta_Credito_Debito';
        } elseif ($data['paid_by_id'] == 5) {
            $paying_method = 'Cheque';
        } elseif ($data['paid_by_id'] == 8) {
            $paying_method = 'Paypal';
        } elseif ($data['paid_by_id'] == 6) {
            $paying_method = 'Qr_Simple';
        } else {
            $paying_method = 'Deposito';
        }

        $lims_payment_data = new Payment();
        $lims_payment_data->user_id = Auth::id();
        $lims_payment_data->sale_id = $lims_sale_data->id;
        $lims_payment_data->account_id = $data['account_id'];
        $data['payment_reference'] = 'spr-' . date("Ymd") . '-' . date("his");
        $lims_payment_data->payment_reference = $data['payment_reference'];
        $lims_payment_data->amount = $data['amount'];
        $lims_payment_data->change = $data['paying_amount'] - $data['amount'];
        $lims_payment_data->paying_method = $paying_method;
        $lims_payment_data->payment_note = $data['payment_note'];
        $lims_payment_data->save();

        $lims_payment_data = Payment::latest()->first();
        $data['payment_id'] = $lims_payment_data->id;

        if ($paying_method == 'Tarjeta_Regalo') {
            $lims_gift_card_data = GiftCard::find($data['gift_card_id']);
            $lims_gift_card_data->expense += $data['amount'];
            $lims_gift_card_data->save();
            PaymentWithGiftCard::create($data);
        } elseif ($paying_method == 'Tarjeta_Credito_Debito') {
            $lims_pos_setting_data = PosSetting::latest()->first();
            Stripe::setApiKey($lims_pos_setting_data->stripe_secret_key);
            $token = $data['stripeToken'];
            $amount = $data['amount'];

            $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('customer_id', $lims_sale_data->customer_id)->first();

            if (!$lims_payment_with_credit_card_data) {
                // Create a Customer:
                $customer = \Stripe\Customer::create([
                    'source' => $token,
                ]);

                // Charge the Customer instead of the card:
                $charge = \Stripe\Charge::create([
                    'amount' => $amount * 100,
                    'currency' => 'usd',
                    'customer' => $customer->id,
                ]);
                $data['customer_stripe_id'] = $customer->id;
            } else {
                $customer_id =
                    $lims_payment_with_credit_card_data->customer_stripe_id;

                $charge = \Stripe\Charge::create([
                    'amount' => $amount * 100,
                    'currency' => 'usd',
                    'customer' => $customer_id,
                    // Previously stored, then retrieved
                ]);
                $data['customer_stripe_id'] = $customer_id;
            }
            $data['customer_id'] = $lims_sale_data->customer_id;
            $data['charge_id'] = $charge->id;
            PaymentWithCreditCard::create($data);
        } elseif ($paying_method == 'Cheque') {
            PaymentWithCheque::create($data);
        } elseif ($paying_method == 'Paypal') {
            //$provider = new ExpressCheckout;
            $paypal_data['items'] = [];
            $paypal_data['items'][] = [
                'name' => 'Paid Amount',
                'price' => $data['amount'],
                'qty' => 1,
            ];
            $paypal_data['invoice_id'] = $lims_payment_data->payment_reference;
            $paypal_data['invoice_description'] = "Reference: {$paypal_data['invoice_id']}";
            $paypal_data['return_url'] = url('/sale/paypalPaymentSuccess/' . $lims_payment_data->id);
            $paypal_data['cancel_url'] = url('/sale');

            $total = 0;
            foreach ($paypal_data['items'] as $item) {
                $total += $item['price'] * $item['qty'];
            }

            $paypal_data['total'] = $total;
            //$response = $provider->setExpressCheckout($paypal_data);
            $response['paypal_link'] = "#";
            return redirect($response['paypal_link']);
        } elseif ($paying_method == 'Deposito') {
            $lims_customer_data->expense += $data['amount'];
            $lims_customer_data->save();
        }
        $message = 'Payment created successfully';
        if ($lims_customer_data->email) {
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['sale_reference'] = $lims_sale_data->reference_no;
            $mail_data['payment_reference'] = $lims_payment_data->payment_reference;
            $mail_data['payment_method'] = $lims_payment_data->paying_method;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_payment_data->amount;
            try {
                Mail::send('mail.payment_details', $mail_data, function ($message) use ($mail_data) {
                    $message->to($mail_data['email'])->subject('Payment Details');
                });
            } catch (\Exception $e) {
                $message = 'Payment created successfully. Please setup your <a href="setting/mail_setting">mail setting</a> to send mail.';
            }
        }
        return redirect('sales')->with('message', $message);
    }

    public function getPayment($id)
    {
        $lims_payment_list = Payment::where('sale_id', $id)->get();
        $date = [];
        $payment_reference = [];
        $paid_amount = [];
        $paying_method = [];
        $payment_id = [];
        $payment_note = [];
        $gift_card_id = [];
        $cheque_no = [];
        $change = [];
        $paying_amount = [];
        $account_name = [];
        $account_id = [];

        foreach ($lims_payment_list as $payment) {
            $date[] = date(config('date_format'), strtotime($payment->created_at->toDateString())) . ' ' . $payment->created_at->toTimeString();
            $payment_reference[] = $payment->payment_reference;
            $paid_amount[] = $payment->amount;
            $change[] = $payment->change;
            $paying_method[] = $payment->paying_method;
            $paying_amount[] = $payment->amount + $payment->change;
            if ($payment->paying_method == 'Gift Card') {
                $lims_payment_gift_card_data = PaymentWithGiftCard::where('payment_id', $payment->id)->first();
                $gift_card_id[] = $lims_payment_gift_card_data->gift_card_id;
            } elseif ($payment->paying_method == 'Cheque') {
                $lims_payment_cheque_data = PaymentWithCheque::where('payment_id', $payment->id)->first();
                $cheque_no[] = $lims_payment_cheque_data->cheque_no;
            } else {
                $cheque_no[] = $gift_card_id[] = null;
            }
            $payment_id[] = $payment->id;
            $payment_note[] = $payment->payment_note;
            $lims_account_data = Account::find($payment->account_id);
            $account_name[] = $lims_account_data->name;
            $account_id[] = $lims_account_data->id;
        }
        $payments[] = $date;
        $payments[] = $payment_reference;
        $payments[] = $paid_amount;
        $payments[] = $paying_method;
        $payments[] = $payment_id;
        $payments[] = $payment_note;
        $payments[] = $cheque_no;
        $payments[] = $gift_card_id;
        $payments[] = $change;
        $payments[] = $paying_amount;
        $payments[] = $account_name;
        $payments[] = $account_id;

        return $payments;
    }

    public function updatePayment(Request $request)
    {
        $data = $request->all();
        $lims_payment_data = Payment::find($data['payment_id']);
        $lims_sale_data = Sale::find($lims_payment_data->sale_id);
        $lims_customer_data = Customer::find($lims_sale_data->customer_id);
        //updating sale table
        $amount_dif = $lims_payment_data->amount - $data['edit_amount'];
        $lims_sale_data->paid_amount = $lims_sale_data->paid_amount - $amount_dif;
        $balance = $lims_sale_data->grand_total - $lims_sale_data->paid_amount;
        if ($balance > 0 || $balance < 0) {
            $lims_sale_data->payment_status = 2;
        } elseif ($balance == 0) {
            $lims_sale_data->payment_status = 4;
        }

        $lims_sale_data->save();

        if ($lims_payment_data->paying_method == 'Deposito') {
            $lims_customer_data->expense -= $lims_payment_data->amount;
            $lims_customer_data->save();
        }
        if ($data['edit_paid_by_id'] == 1) {
            $lims_payment_data->paying_method = 'Efectivo';
        } elseif ($data['edit_paid_by_id'] == 3) {
            if ($lims_payment_data->paying_method == 'Tarjeta_Regalo') {
                $lims_payment_gift_card_data = PaymentWithGiftCard::where('payment_id', $data['payment_id'])->first();

                $lims_gift_card_data = GiftCard::find($lims_payment_gift_card_data->gift_card_id);
                $lims_gift_card_data->expense -= $lims_payment_data->amount;
                $lims_gift_card_data->save();

                $lims_gift_card_data = GiftCard::find($data['gift_card_id']);
                $lims_gift_card_data->expense += $data['edit_amount'];
                $lims_gift_card_data->save();

                $lims_payment_gift_card_data->gift_card_id = $data['gift_card_id'];
                $lims_payment_gift_card_data->save();
            } else {
                $lims_payment_data->paying_method = 'Tarjeta_Regalo';
                $lims_gift_card_data = GiftCard::find($data['gift_card_id']);
                $lims_gift_card_data->expense += $data['edit_amount'];
                $lims_gift_card_data->save();
                PaymentWithGiftCard::create($data);
            }
        } elseif ($data['edit_paid_by_id'] == 4) {
            $lims_pos_setting_data = PosSetting::latest()->first();
            Stripe::setApiKey($lims_pos_setting_data->stripe_secret_key);
            if ($lims_payment_data->paying_method == 'Tarjeta_Credito_Debito') {
                $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('payment_id', $lims_payment_data->id)->first();

                \Stripe\Refund::create(
                    array(
                        "charge" => $lims_payment_with_credit_card_data->charge_id,
                    )
                );

                $customer_id =
                    $lims_payment_with_credit_card_data->customer_stripe_id;

                $charge = \Stripe\Charge::create([
                    'amount' => $data['edit_amount'] * 100,
                    'currency' => 'usd',
                    'customer' => $customer_id,
                ]);
                $lims_payment_with_credit_card_data->charge_id = $charge->id;
                $lims_payment_with_credit_card_data->save();
            } else {
                $token = $data['stripeToken'];
                $amount = $data['edit_amount'];
                $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('customer_id', $lims_sale_data->customer_id)->first();

                if (!$lims_payment_with_credit_card_data) {
                    $customer = \Stripe\Customer::create([
                        'source' => $token,
                    ]);

                    $charge = \Stripe\Charge::create([
                        'amount' => $amount * 100,
                        'currency' => 'usd',
                        'customer' => $customer->id,
                    ]);
                    $data['customer_stripe_id'] = $customer->id;
                } else {
                    $customer_id =
                        $lims_payment_with_credit_card_data->customer_stripe_id;

                    $charge = \Stripe\Charge::create([
                        'amount' => $amount * 100,
                        'currency' => 'usd',
                        'customer' => $customer_id,
                    ]);
                    $data['customer_stripe_id'] = $customer_id;
                }
                $data['customer_id'] = $lims_sale_data->customer_id;
                $data['charge_id'] = $charge->id;
                PaymentWithCreditCard::create($data);
            }
            $lims_payment_data->paying_method = 'Tarjeta Crédito/Débito';
        } elseif ($data['edit_paid_by_id'] == 5) {
            if ($lims_payment_data->paying_method == 'Cheque') {
                $lims_payment_cheque_data = PaymentWithCheque::where('payment_id', $data['payment_id'])->first();
                $lims_payment_cheque_data->cheque_no = $data['edit_cheque_no'];
                $lims_payment_cheque_data->save();
            } else {
                $lims_payment_data->paying_method = 'Cheque';
                $data['cheque_no'] = $data['edit_cheque_no'];
                PaymentWithCheque::create($data);
            }
        } elseif ($data['edit_paid_by_id'] == 8) {
            //updating payment data
            $lims_payment_data->amount = $data['edit_amount'];
            $lims_payment_data->paying_method = 'Paypal';
            $lims_payment_data->payment_note = $data['edit_payment_note'];
            $lims_payment_data->save();

            //$provider = new ExpressCheckout;
            $paypal_data['items'] = [];
            $paypal_data['items'][] = [
                'name' => 'Paid Amount',
                'price' => $data['edit_amount'],
                'qty' => 1,
            ];
            $paypal_data['invoice_id'] = $lims_payment_data->payment_reference;
            $paypal_data['invoice_description'] = "Reference: {$paypal_data['invoice_id']}";
            $paypal_data['return_url'] = url('/sale/paypalPaymentSuccess/' . $lims_payment_data->id);
            $paypal_data['cancel_url'] = url('/sale');

            $total = 0;
            foreach ($paypal_data['items'] as $item) {
                $total += $item['price'] * $item['qty'];
            }

            $paypal_data['total'] = $total;
            //$response = $provider->setExpressCheckout($paypal_data);
            $response['paypal_link'] = "#";
            return redirect($response['paypal_link']);
        } elseif ($data['edit_paid_by_id'] == 6 || $data['edit_paid_by_id'] == 11) {
            // QR simple — no modifica el campo expense del cliente
            $lims_payment_data->paying_method = 'Qr_simple';
        } elseif ($data['edit_paid_by_id'] == 7) {
            // Depósito explícito
            $lims_payment_data->paying_method = 'Deposito';
            $lims_customer_data->expense += $data['edit_amount'];
            $lims_customer_data->save();
        } else {
            // Fallback: cualquier otro ID no reconocido
            $lims_payment_data->paying_method = 'Deposito';
            $lims_customer_data->expense += $data['edit_amount'];
            $lims_customer_data->save();
        }
        //updating payment data
        $lims_payment_data->account_id = $data['account_id'];
        $lims_payment_data->amount = $data['edit_amount'];
        $lims_payment_data->change = $data['edit_paying_amount'] - $data['edit_amount'];
        $lims_payment_data->payment_note = $data['edit_payment_note'];
        $lims_payment_data->save();
        $message = 'Pago actualizado con éxito.';
        //collecting male data
        if ($lims_customer_data->email) {
            $mail_data['email'] = $lims_customer_data->email;
            $mail_data['sale_reference'] = $lims_sale_data->reference_no;
            $mail_data['payment_reference'] = $lims_payment_data->payment_reference;
            $mail_data['payment_method'] = $lims_payment_data->paying_method;
            $mail_data['grand_total'] = $lims_sale_data->grand_total;
            $mail_data['paid_amount'] = $lims_payment_data->amount;
            try {
                Mail::send('mail.payment_details', $mail_data, function ($message) use ($mail_data) {
                    $message->to($mail_data['email'])->subject('Payment Details');
                });
            } catch (\Exception $e) {
                $message = 'Pago actualizado con éxito. Please setup your <a href="setting/mail_setting">mail setting</a> to send mail.';
            }
        }
        return redirect('sales')->with('message', $message);
    }

    public function deletePayment(Request $request)
    {
        $lims_payment_data = Payment::find($request['id']);
        $lims_sale_data = Sale::where('id', $lims_payment_data->sale_id)->first();
        $lims_sale_data->paid_amount -= $lims_payment_data->amount;
        $balance = $lims_sale_data->grand_total - $lims_sale_data->paid_amount;
        if ($balance > 0 || $balance < 0) {
            $lims_sale_data->payment_status = 2;
        } elseif ($balance == 0) {
            $lims_sale_data->payment_status = 4;
        }

        $lims_sale_data->save();

        if ($lims_payment_data->paying_method == 'Tarjeta_Regalo') {
            $lims_payment_gift_card_data = PaymentWithGiftCard::where('payment_id', $request['id'])->first();
            $lims_gift_card_data = GiftCard::find($lims_payment_gift_card_data->gift_card_id);
            $lims_gift_card_data->expense -= $lims_payment_data->amount;
            $lims_gift_card_data->save();
            $lims_payment_gift_card_data->delete();
        } elseif ($lims_payment_data->paying_method == 'Tarjeta_Credito_Debito') {
            $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('payment_id', $request['id'])->first();
            $lims_pos_setting_data = PosSetting::latest()->first();
            Stripe::setApiKey($lims_pos_setting_data->stripe_secret_key);
            \Stripe\Refund::create(
                array(
                    "charge" => $lims_payment_with_credit_card_data->charge_id,
                )
            );

            $lims_payment_with_credit_card_data->delete();
        } elseif ($lims_payment_data->paying_method == 'Cheque') {
            $lims_payment_cheque_data = PaymentWithCheque::where('payment_id', $request['id'])->first();
            $lims_payment_cheque_data->delete();
        } elseif ($lims_payment_data->paying_method == 'Paypal') {
            $lims_payment_paypal_data = PaymentWithPaypal::where('payment_id', $request['id'])->first();
            if ($lims_payment_paypal_data) {
                //$provider = new ExpressCheckout;
                //$response = $provider->refundTransaction($lims_payment_paypal_data->transaction_id);
                $lims_payment_paypal_data->delete();
            }
        } elseif ($lims_payment_data->paying_method == 'Deposito') {
            $lims_customer_data = Customer::find($lims_sale_data->customer_id);
            $lims_customer_data->expense -= $lims_payment_data->amount;
            $lims_customer_data->save();
        }
        $lims_payment_data->delete();
        return redirect('sales')->with('not_permitted', 'Pago eliminado con éxito');
    }

    public function deleteBySelection(Request $request)
    {
        $sale_id = $request['saleIdArray'];
        $message = 'Ventas eliminado con éxito ';
        foreach ($sale_id as $id) {
            $lims_sale_data = Sale::find($id);
            $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
            $lims_delivery_data = Delivery::where('sale_id', $id)->first();
            if ($lims_sale_data->sale_status == 3) {
                $message .= 'Borradores eliminado con éxito';
            }

            foreach ($lims_product_sale_data as $product_sale) {
                $lims_product_data = Product::find($product_sale->product_id);
                //adjust product quantity
                if (
                    ($lims_sale_data->sale_status == 1 || $lims_sale_data->sale_status == 4) &&
                    ($lims_product_data->type == 'combo' || $lims_product_data->type == 'producto_terminado')
                ) {
                    $product_list = explode(",", $lims_product_data->product_list);
                    $qty_list = explode(",", $lims_product_data->qty_list);
                    $sale_lote_list = LoteSale::where('sale_id', $lims_sale_data->id)->get();
                    foreach ($product_list as $index => $child_id) {
                        $child_data = Product::find($child_id);
                        if ($child_data->unit_id != 0 && $child_data->type != 'digital') {
                            $child_warehouse_data = Product_Warehouse::where([
                                ['product_id', $child_id],
                                ['warehouse_id', $lims_sale_data->warehouse_id],
                            ])->first();

                            $child_data->qty += $product_sale->qty * $qty_list[$index];
                            $child_warehouse_data->qty += $product_sale->qty * $qty_list[$index];
                            //** Delete Lote of product */
                            foreach ($sale_lote_list as $lote_sale) {
                                $lote_product = ProductLote::find($lote_sale->lote_id);
                                if ($lote_product != null && $lote_product->idproduct == $child_id) {
                                    $lote_product->stock += $qty_list[$index];
                                    $lote_product->save();
                                    $lote_sale->delete();
                                }
                            }
                            $child_data->save();
                            $child_warehouse_data->save();
                        }
                    }
                } elseif (($lims_sale_data->sale_status == 1) && ($product_sale->sale_unit_id != 0)) {
                    //$lims_sale_unit_data = Unit::find($product_sale->sale_unit_id);
                    $sale_lote_list = LoteSale::where('sale_id', $lims_sale_data->id)->get();
                    /*if ($lims_sale_unit_data->operator == '*')
                    $product_sale->qty = $product_sale->qty * $lims_sale_unit_data->operation_value;
                    else
                    $product_sale->qty = $product_sale->qty / $lims_sale_unit_data->operation_value;
                    */
                    $product_sale->qty = $product_sale->qty * 1;

                    if ($product_sale->variant_id) {
                        $lims_product_variant_data = ProductVariant::select('id', 'qty')->FindExactProduct($lims_product_data->id, $product_sale->variant_id)->first();
                        $lims_product_warehouse_data = Product_Warehouse::FindProductWithVariant($lims_product_data->id, $product_sale->variant_id, $lims_sale_data->warehouse_id)->first();
                        $lims_product_variant_data->qty += $product_sale->qty;
                        $lims_product_variant_data->save();
                    } else {
                        $lims_product_warehouse_data = Product_Warehouse::FindProductWithoutVariant($lims_product_data->id, $lims_sale_data->warehouse_id)->first();
                    }
                    //** Delete Lote of product */
                    foreach ($sale_lote_list as $lote_sale) {
                        $lote_product = ProductLote::find($lote_sale->lote_id);
                        if ($lote_product != null && $lote_product->idproduct == $lims_product_data->id) {
                            $lote_product->stock += $product_sale->qty;
                            $lote_product->save();
                            $lote_sale->delete();
                        }
                    }
                    if ($lims_product_warehouse_data) {
                        $lims_product_data->qty += $product_sale->qty;
                        $lims_product_warehouse_data->qty += $product_sale->qty;
                        $lims_product_data->save();
                        $lims_product_warehouse_data->save();
                    }
                }
                $product_sale->delete();
            }
            $lims_payment_data = Payment::where('sale_id', $id)->get();
            foreach ($lims_payment_data as $payment) {
                if ($payment->paying_method == 'Tarjeta_Regalo') {
                    $lims_payment_with_gift_card_data = PaymentWithGiftCard::where('payment_id', $payment->id)->first();
                    $lims_gift_card_data = GiftCard::find($lims_payment_with_gift_card_data->gift_card_id);
                    $lims_gift_card_data->expense -= $payment->amount;
                    $lims_gift_card_data->save();
                    $lims_payment_with_gift_card_data->delete();
                } elseif ($payment->paying_method == 'Cheque') {
                    $lims_payment_cheque_data = PaymentWithCheque::where('payment_id', $payment->id)->first();
                    $lims_payment_cheque_data->delete();
                } elseif ($payment->paying_method == 'Tarjeta_Credito_Debito') {
                    $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('payment_id', $payment->id)->first();
                    $lims_payment_with_credit_card_data->delete();
                } elseif ($payment->paying_method == 'Paypal') {
                    $lims_payment_paypal_data = PaymentWithPaypal::where('payment_id', $payment->id)->first();
                    if ($lims_payment_paypal_data) {
                        $lims_payment_paypal_data->delete();
                    }
                } elseif ($payment->paying_method == 'Deposito') {
                    $lims_customer_data = Customer::find($lims_sale_data->customer_id);
                    $lims_customer_data->expense -= $payment->amount;
                    $lims_customer_data->save();
                }
                $payment->delete();
            }
            if ($lims_delivery_data) {
                $lims_delivery_data->delete();
            }

            if ($lims_sale_data->coupon_id) {
                $lims_coupon_data = Coupon::find($lims_sale_data->coupon_id);
                $lims_coupon_data->used -= 1;
                $lims_coupon_data->save();
            }
            $lims_sale_data->delete();
        }
        return $message;
    }

    public function destroy($id)
    {
        $url = url()->previous();
        $lims_sale_data = Sale::find($id);
        $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
        $lims_delivery_data = Delivery::where('sale_id', $id)->first();
        if ($lims_sale_data->sale_status == 3) {
            $message = 'Borrador eliminado con éxito';
        } else {
            $message = 'Venta eliminado con éxito';
        }

        foreach ($lims_product_sale_data as $product_sale) {
            $lims_product_data = Product::find($product_sale->product_id);
            //adjust product quantity
            if (
                ($lims_sale_data->sale_status == 1 || $lims_sale_data->sale_status == 4) && ($lims_product_data->type == 'combo' ||
                    $lims_product_data->type == 'producto_terminado')
            ) {
                $product_list = explode(",", $lims_product_data->product_list);
                $qty_list = explode(",", $lims_product_data->qty_list);
                $sale_lote_list = LoteSale::where('sale_id', $lims_sale_data->id)->get();
                foreach ($product_list as $index => $child_id) {
                    $child_data = Product::find($child_id);
                    if ($child_data->unit_id != 0 && $child_data->type != 'digital') {
                        $child_warehouse_data = Product_Warehouse::where([
                            ['product_id', $child_id],
                            ['warehouse_id', $lims_sale_data->warehouse_id],
                        ])->first();

                        $child_data->qty += $product_sale->qty * $qty_list[$index];
                        $child_warehouse_data->qty += $product_sale->qty * $qty_list[$index];
                        $qty = $product_sale->qty * $qty_list[$index];

                        //** Delete Lote of product */
                        foreach ($sale_lote_list as $lote_sale) {
                            $lote_product = ProductLote::find($lote_sale->lote_id);
                            if ($lote_product != null && $lote_product->idproduct == $child_id) {
                                $lote_product->stock += $qty;
                                $lote_product->save();
                                $lote_sale->delete();
                            }
                        }
                        $child_data->save();
                        $child_warehouse_data->save();
                    }
                }
            } elseif (($lims_sale_data->sale_status == 1) && ($product_sale->sale_unit_id != 0)) {
                //$lims_sale_unit_data = Unit::find($product_sale->sale_unit_id);
                $sale_lote_list = LoteSale::where('sale_id', $lims_sale_data->id)->get();
                /*if ($lims_sale_unit_data->operator == '*')
                $product_sale->qty = $product_sale->qty * $lims_sale_unit_data->operation_value;
                else
                $product_sale->qty = $product_sale->qty / $lims_sale_unit_data->operation_value;
                */
                $product_sale->qty = $product_sale->qty * 1;

                if ($product_sale->variant_id) {
                    $lims_product_variant_data = ProductVariant::select('id', 'qty')->FindExactProduct($lims_product_data->id, $product_sale->variant_id)->first();
                    $lims_product_warehouse_data = Product_Warehouse::FindProductWithVariant($lims_product_data->id, $product_sale->variant_id, $lims_sale_data->warehouse_id)->first();
                    $lims_product_variant_data->qty += $product_sale->qty;
                    $lims_product_variant_data->save();
                } else {
                    $lims_product_warehouse_data = Product_Warehouse::FindProductWithoutVariant($lims_product_data->id, $lims_sale_data->warehouse_id)->first();
                }
                //** Delete Lote of product */
                foreach ($sale_lote_list as $lote_sale) {
                    $lote_product = ProductLote::find($lote_sale->lote_id);
                    if ($lote_product != null && $lote_product->idproduct == $lims_product_data->id) {
                        $lote_product->stock += $product_sale->qty;
                        $lote_product->save();
                        $lote_sale->delete();
                    }
                }
                if ($lims_product_warehouse_data) {
                    $lims_product_data->qty += $product_sale->qty;
                    $lims_product_warehouse_data->qty += $product_sale->qty;
                    $lims_product_data->save();
                    $lims_product_warehouse_data->save();
                }
            }
            $product_sale->delete();
        }
        $lims_payment_data = Payment::where('sale_id', $id)->get();
        foreach ($lims_payment_data as $payment) {
            if ($payment->paying_method == 'Tarjeta_Regalo') {
                $lims_payment_with_gift_card_data = PaymentWithGiftCard::where('payment_id', $payment->id)->first();
                $lims_gift_card_data = GiftCard::find($lims_payment_with_gift_card_data->gift_card_id);
                $lims_gift_card_data->expense -= $payment->amount;
                $lims_gift_card_data->save();
                $lims_payment_with_gift_card_data->delete();
            } elseif ($payment->paying_method == 'Cheque') {
                $lims_payment_cheque_data = PaymentWithCheque::where('payment_id', $payment->id)->first();
                $lims_payment_cheque_data->delete();
            } elseif ($payment->paying_method == 'Tarjeta_Credito_Debito') {
                $lims_payment_with_credit_card_data = PaymentWithCreditCard::where('payment_id', $payment->id)->first();
                $lims_payment_with_credit_card_data->delete();
            } elseif ($payment->paying_method == 'Paypal') {
                $lims_payment_paypal_data = PaymentWithPaypal::where('payment_id', $payment->id)->first();
                if ($lims_payment_paypal_data) {
                    $lims_payment_paypal_data->delete();
                }
            } elseif ($payment->paying_method == 'Deposito') {
                $lims_customer_data = Customer::find($lims_sale_data->customer_id);
                $lims_customer_data->expense -= $payment->amount;
                $lims_customer_data->save();
            }
            $payment->delete();
        }
        if ($lims_delivery_data) {
            $lims_delivery_data->delete();
        }

        if ($lims_sale_data->coupon_id) {
            $lims_coupon_data = Coupon::find($lims_sale_data->coupon_id);
            $lims_coupon_data->used -= 1;
            $lims_coupon_data->save();
        }
        $lims_sale_data->delete();
        return Redirect::to($url)->with('not_permitted', $message);
    }

    /**
     * Display the specified sale.
     * Método requerido por Route::resource
     */
    public function show($id)
    {
        $role = Role::find(Auth::user()->role_id);
        if ($role->hasPermissionTo('sales-edit')) {
            $lims_sale_data = Sale::find($id);
            
            if (!$lims_sale_data) {
                return redirect()->back()->with('not_permitted', 'Venta no encontrada');
            }
            
            $lims_product_sale_data = Product_Sale::where('sale_id', $id)->get();
            $lims_biller_data = Biller::find($lims_sale_data->biller_id);
            $lims_warehouse_data = Warehouse::find($lims_sale_data->warehouse_id);
            $lims_customer_data = Customer::find($lims_sale_data->customer_id);
            $lims_payment_data = Payment::where('sale_id', $id)->get();
            
            return view('sale.show', compact(
                'lims_sale_data',
                'lims_product_sale_data',
                'lims_biller_data',
                'lims_warehouse_data',
                'lims_customer_data',
                'lims_payment_data'
            ));
        } else {
            return redirect()->back()->with('not_permitted', 'Lo siento! No tienes permiso para ver esta venta.');
        }
    }

    public function getCliente($id)
    {
        $data = Customer::find($id);
        if (!$data) {
            $data = Customer::withoutGlobalScope('company')->find($id);
        }
        
        if (!$data) {
            $data = Customer::where('is_active', true)->first();
        }

        if (!$data) {
            return response()->json([
                'id' => $id,
                'name' => 'SIN NOMBRE',
                'email' => '',
                'valor_documento' => '0',
                'tipo_documento' => 5,
                'is_tasadignidad' => 0,
                'is_ley1886' => 0,
                'porcentaje_ley1886' => 0,
                'porcentaje_tasadignidad' => 0
            ]);
        }
        
        $nit_data = CustomerNit::where([
            'tipo_documento' => $data->tipo_documento,
            'valor_documento' => $data->valor_documento
        ])->first();
        
        if ($nit_data != null) {
            $data->email = $nit_data->email;
        }
        
        return response()->json($data);
    }

    public function anularVentaFacturada(Request $request)
    {
        $data = $request->all();

    
    
    
        $tipo_id = false;
        $identificador = null;

        if (!empty($data['sale_anulacion_id'] ?? null)) {
            $identificador = $data['sale_anulacion_id'];
            $tipo_id = false;
        } elseif (!empty($data['cuf_anulacion_id'] ?? null)) {
            $identificador = $data['cuf_anulacion_id'];
            $tipo_id = true;
        }

        if (!$identificador) {
            Log::warning('anularVentaFacturada - Falta identificador', ['data' => $data]);
            $resp = ['estado' => false, 'mensaje' => 'Falta identificador de venta/factura.'];
            return $tipo_id ? $resp : redirect()->back()->withErrors($resp['mensaje']);
        }

        $identificador = is_string($identificador) ? trim($identificador) : $identificador;
        $identificador_clean = is_string($identificador)
            ? trim(preg_replace('/\s+/', '', $identificador))
            : $identificador;

        $motivo_anulacion_id = $data['motivo_anulacion_id'] ?? null;
        $punto_venta_id      = $data['punto_venta_id'] ?? null;
        $sucursal_id         = $data['sucursal_id'] ?? null;

        if ($motivo_anulacion_id === null || trim((string) $motivo_anulacion_id) === '') {
            return response()->json(['estado' => false, 'mensaje' => 'Debe seleccionar un motivo de anulación.'], 422);
        }

        $motivoExiste = SiatParametricaVario::where('tipo_clasificador', 'motivoAnulacion')
            ->where('codigo_clasificador', (string) $motivo_anulacion_id)
            ->exists();

        if (!$motivoExiste) {
            return response()->json(['estado' => false, 'mensaje' => 'El motivo de anulación seleccionado no es válido.'], 422);
        }

        $send_whatsapp  = filter_var($data['send_whatsapp'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $whatsapp_phone = $data['whatsapp_phone'] ?? null;
        $whatsapp_phone = is_string($whatsapp_phone) ? trim($whatsapp_phone) : $whatsapp_phone;

        $req_factura_numero  = $data['factura_numero'] ?? null;
        $req_factura_cliente = $data['factura_cliente'] ?? null;
        $req_factura_nit     = $data['factura_nit'] ?? null;
        $req_factura_total   = $data['factura_total'] ?? null;
        $req_factura_fecha   = $data['factura_fecha'] ?? null;

        Log::info('anularVentaFacturada - Datos recibidos:', [
            'tipo_id' => $tipo_id,
            'identificador' => $identificador_clean,
            'motivo' => $motivo_anulacion_id,
            'punto_venta' => $punto_venta_id,
            'sucursal' => $sucursal_id,
            'send_whatsapp' => $send_whatsapp,
            'whatsapp_phone' => $whatsapp_phone,
            'req_factura_numero' => $req_factura_numero,
            'req_factura_cliente' => $req_factura_cliente,
            'req_factura_nit' => $req_factura_nit,
            'req_factura_total' => $req_factura_total,
        ]);

        // Pre-fetch ANTES de anular: anularFactura() pondrá cuf = null en la BD.
        // Necesitamos los datos para el WhatsApp ANTES de que se borren.
        $wa_customer_sale = null;
        $wa_sale          = null;
        if (!$tipo_id) {
            $wa_sale          = Sale::find($identificador_clean);
            $wa_customer_sale = CustomerSale::where('sale_id', $identificador_clean)->first();
        } else {
            $wa_customer_sale = CustomerSale::where('cuf', $identificador_clean)->first();
            if ($wa_customer_sale) {
                $wa_sale = Sale::find($wa_customer_sale->sale_id);
            }
        }

        $cufParaValidacion = $tipo_id ? $identificador_clean : ($wa_customer_sale->cuf ?? null);
        if (
            $cufParaValidacion
            && (!$wa_customer_sale || (int) ($wa_customer_sale->codigo_documento_sector ?? 1) !== 24)
        ) {
            $ncdActivas = $this->obtenerNotasCreditoDebitoActivasPorCuf(
                [$cufParaValidacion],
                Auth::check() ? Auth::user()->company_id : null
            );
            if (!empty($ncdActivas[$cufParaValidacion])) {
                $nros = $ncdActivas[$cufParaValidacion]['nro_notas'] ?? [];
                $detalleNotas = !empty($nros) ? ' (N° ' . implode(', ', $nros) . ')' : '';
                $msgNcd = 'No se puede anular la factura porque tiene una Nota de Crédito-Débito vigente asociada' . $detalleNotas . ' (RND Nº 102100000011). Debe anular primero la Nota de Crédito-Débito para liberar la factura.';
                $respNcd = ['estado' => false, 'mensaje' => $msgNcd];
                return $tipo_id ? $respNcd : redirect()->back()->withErrors($msgNcd);
            }
        }

        $respuesta = $this->anularFactura($identificador_clean, $motivo_anulacion_id, $tipo_id, $punto_venta_id, $sucursal_id);
        Log::info("Response Front => " . json_encode($respuesta));

        $anulacion_ok = $send_whatsapp && !empty($respuesta['estado']);

        if ($anulacion_ok) {
            try {
                if (!\App\Helpers\WhatsAppHelper::hasActiveSession()) {
                    Log::warning('No se envía WhatsApp: no hay sesión activa');
                } else {
                    // Usar datos pre-fetchados (CUF ya fue limpiado en BD por anularFactura)
                    $sale          = $wa_sale;
                    $customer_sale = $wa_customer_sale;
                    $customer      = null;

                    if ($sale) {
                        $customer = Customer::find($sale->customer_id);
                    }

                    Log::info('Búsqueda local (para WhatsApp)', [
                        'customer_sale_found' => $customer_sale ? 'Sí' : 'No',
                        'sale_found' => $sale ? 'Sí' : 'No',
                    ]);

                
                    $phone_to_send = $whatsapp_phone ?: ($customer ? trim((string)$customer->phone_number) : null);
                    if (!$phone_to_send) {
                        Log::warning('No se puede enviar WhatsApp - Falta teléfono', [
                            'phone_param' => $whatsapp_phone,
                            'customer_phone' => $customer->phone_number ?? null,
                        ]);
                    } else {                    
                        $general_setting = GeneralSetting::current();
                        $company_name = $general_setting->site_title ?? 'Empresa';

                        $motivo = $this->obtenerDescripcionMotivo($motivo_anulacion_id) ?? 'No especificado';
                    
                        $nro_factura = $req_factura_numero
                            ?: ($customer_sale->nro_factura ?? $customer_sale->nro_factura_manual ?? null);
                    
                        $razon_social = $req_factura_cliente
                            ?: ($customer_sale->razon_social ?? ($customer->name ?? null));
                    
                        $nit = $req_factura_nit
                            ?: ($customer_sale->valor_documento ?? null);
                    
                        $cuf = $tipo_id ? $identificador_clean : ($customer_sale->cuf ?? null);

                        $monto = null;
                        if ($req_factura_total !== null && $req_factura_total !== '') {
                            $monto = (float) str_replace(',', '.', (string)$req_factura_total);
                        } else {
                            $monto = $sale->grand_total ?? 0;
                        }
                        $nro_factura = $nro_factura ?: 'N/A';
                        $razon_social = $razon_social ?: 'Cliente';
                        $nit = $nit ?: 'N/A';
                        $cuf = $cuf ?: 'N/A';

                        $fecha_anulacion = date('d/m/Y H:i');
                    
                        $mensaje  = "*" . $company_name . "*\n\n";
                        $mensaje .= "*FACTURA ANULADA*\n\n";
                        $mensaje .= "Estimado(a): *" . $razon_social . "*\n\n";
                        $mensaje .= "Le informamos que la siguiente factura fue *ANULADA*:\n\n";
                        $mensaje .= "*N° Factura:* " . $nro_factura . "\n";
                        $mensaje .= "*NIT/CI:* " . $nit . "\n";
                        $mensaje .= "*Monto:* Bs. " . number_format((float)$monto, 2) . "\n";
                        $mensaje .= "*Motivo:* " . $motivo . "\n";
                        $mensaje .= "*Fecha de anulación:* " . $fecha_anulacion . "\n\n";
                        $mensaje .= "Gracias por su preferencia.";

                        Log::info('WhatsApp - Mensaje final', [
                            'phone' => $phone_to_send,
                            'nro_factura' => $nro_factura,
                            'nit' => $nit,
                            'cuf' => $cuf,
                            'monto' => $monto,
                            'fuente' => [
                                'factura_numero_req' => (bool)$req_factura_numero,
                                'factura_cliente_req' => (bool)$req_factura_cliente,
                                'factura_nit_req' => (bool)$req_factura_nit,
                                'factura_total_req' => (bool)$req_factura_total,
                                'customer_sale' => (bool)$customer_sale,
                                'sale' => (bool)$sale,
                            ]
                        ]);
                        $wa = \App\Helpers\WhatsAppHelper::sendText($phone_to_send, $mensaje);

                        if (!empty($wa['success'])) {
                            Log::info('WhatsApp enviado exitosamente (anulación)', [
                                'tipo_id' => $tipo_id,
                                'sale_id' => $sale->id ?? null,
                                'nro_factura' => $nro_factura,
                                'cuf' => $cuf,
                                'phone' => $phone_to_send,
                                'wa_status' => $wa['status'] ?? null,
                            ]);
                        } else {
                            Log::warning('Error al enviar WhatsApp (anulación)', [
                                'tipo_id' => $tipo_id,
                                'sale_id' => $sale->id ?? null,
                                'nro_factura' => $nro_factura,
                                'cuf' => $cuf,
                                'phone' => $phone_to_send,
                                'wa_error' => $wa['error'] ?? null,
                                'wa_response' => $wa['response'] ?? null,
                            ]);
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::error('Excepción al enviar WhatsApp de anulación: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        } else {
            Log::info('No se envió WhatsApp', [
                'send_whatsapp' => $send_whatsapp,
                'estado' => $respuesta['estado'] ?? 'N/A',
            ]);
        }

        return $tipo_id ? $respuesta : redirect()->back();
    }

    /**
     * Revierte la anulación de una factura o nota de ajuste en SIAT y en customer_sales del tenant activo.
     */
    public function revertirAnulacionFactura(Request $request)
    {
        $cuf = trim((string) ($request->input('cuf_anulacion_id') ?? $request->input('cuf') ?? ''));
        $cuf = preg_replace('/\s+/', '', $cuf);

        $motivoAnulacion = $request->input('motivo_anulacion_id') ?? $request->input('codigoMotivoAnulacion');
        $codigoPuntoVenta = $request->input('punto_venta_id') ?? $request->input('codigoPuntoVenta');
        $sucursal = $request->input('sucursal_id') ?? $request->input('sucursal');
        $codigoDocumento = $request->input('codigo_documento_sector') ?? $request->input('codigoDocumento');

        if (
            $cuf === ''
            || $codigoPuntoVenta === null
            || trim((string) $codigoPuntoVenta) === ''
            || $sucursal === null
            || trim((string) $sucursal) === ''
        ) {
            return response()->json([
                'estado'  => false,
                'mensaje' => 'Datos incompletos para revertir la anulación',
            ]);
        }

        $companyId = Auth::check() ? Auth::user()->company_id : null;
        $facturaData = null;

        if ($codigoDocumento === null || trim((string) $codigoDocumento) === '') {
            $facturaData = $this->getFacturaData($cuf);
            if (is_array($facturaData)) {
                $codigoDocumento = $facturaData['codigoDocumentoSector'] ?? null;
            }
        }

        $context = [
            'company_id'              => $companyId,
            'codigo_documento_sector' => $codigoDocumento,
            'factura_data'            => $facturaData,
            'factura_numero'          => $request->input('factura_numero'),
            'factura_nit'             => $request->input('factura_nit'),
        ];

        if ((int) $codigoDocumento === 24) {
            $respuesta = $this->revertirAnulacionNotaAjuste(
                $cuf,
                $motivoAnulacion,
                $codigoPuntoVenta,
                $sucursal,
                24,
                $context
            );
        } else {
            $respuesta = $this->revertirAnulacionFacturaGestionada(
                $cuf,
                $motivoAnulacion,
                $codigoPuntoVenta,
                $sucursal,
                $context
            );
        }

        return response()->json($respuesta);
    }

    /**
     * Consulta el estado de una factura en el servicio SIAT para el tenant activo.
     */
    public function consultarEstadoFacturaSiat(Request $request)
    {
        $cuf = trim((string) ($request->input('cuf') ?? ''));
        $cuf = preg_replace('/\s+/', '', $cuf);
        $codigoPuntoVenta = $request->input('punto_venta_id') ?? $request->input('codigoPuntoVenta');
        $sucursal = $request->input('sucursal_id') ?? $request->input('sucursal');

        if (
            $cuf === ''
            || $codigoPuntoVenta === null
            || trim((string) $codigoPuntoVenta) === ''
            || $sucursal === null
            || trim((string) $sucursal) === ''
        ) {
            return response()->json([
                'estado'  => false,
                'mensaje' => 'Datos incompletos para consultar el estado de la factura en SIAT.',
            ]);
        }

        $companyId = Auth::check() ? Auth::user()->company_id : null;

        $respuesta = $this->consultarEstadoFacturaGestionada(
            $cuf,
            $codigoPuntoVenta,
            $sucursal,
            [
                'company_id' => $companyId,
                'url_qr'     => $request->input('url_qr'),
            ]
        );

        return response()->json($respuesta);
    }

    /**
     * Identifica facturas que tienen al menos una Nota de Crédito-Débito vigente asociada en el tenant activo.
     * Retorna un mapa indexado por el CUF de la factura original: [cuf => ['count' => int, 'nro_notas' => array]].
     */
    private function obtenerNotasCreditoDebitoActivasPorCuf(array $cufs, $companyId = null): array
    {
        $cufsLimpios = array_values(array_unique(array_filter(array_map(function ($c) {
            return trim((string) $c);
        }, $cufs))));

        if (empty($cufsLimpios)) {
            return [];
        }

        $companyId = $companyId ?? (Auth::check() ? Auth::user()->company_id : null);
        $resultado = [];

        $csQuery = function () use ($companyId) {
            return $companyId !== null
                ? CustomerSale::withoutGlobalScope('company')->where('company_id', $companyId)
                : CustomerSale::query();
        };

        // 1. Vincular CUF original -> sale_id y buscar Notas de Crédito-Débito (sector 24) vigentes para esos sale_id
        $origPorSaleId = $csQuery()
            ->whereIn('cuf', $cufsLimpios)
            ->where(function ($q) {
                $q->whereNull('codigo_documento_sector')
                  ->orWhere('codigo_documento_sector', '!=', 24);
            })
            ->get(['sale_id', 'cuf']);

        $saleIdACufs = [];
        foreach ($origPorSaleId as $row) {
            if (!empty($row->sale_id) && !empty($row->cuf)) {
                $saleIdACufs[(int) $row->sale_id][] = trim((string) $row->cuf);
            }
        }

        if (!empty($saleIdACufs)) {
            $notasSector24 = $csQuery()
                ->whereIn('sale_id', array_keys($saleIdACufs))
                ->where('codigo_documento_sector', 24)
                ->where(function ($q) {
                    $q->whereNull('estado_factura')
                      ->orWhereRaw("UPPER(TRIM(estado_factura)) != 'ANULADO'");
                })
                ->get(['sale_id', 'nro_factura', 'nro_factura_manual']);

            foreach ($notasSector24 as $nota) {
                $nro = $nota->nro_factura ?? $nota->nro_factura_manual;
                foreach ($saleIdACufs[(int) $nota->sale_id] ?? [] as $origCuf) {
                    if (!isset($resultado[$origCuf])) {
                        $resultado[$origCuf] = ['count' => 0, 'nro_notas' => []];
                    }
                    $resultado[$origCuf]['count']++;
                    if ($nro !== null && $nro !== '' && !in_array($nro, $resultado[$origCuf]['nro_notas'])) {
                        $resultado[$origCuf]['nro_notas'][] = $nro;
                    }
                }
            }
        }

        // 2. Respaldo por tabla returns (returns.cuf apunta al CUF original) excluyendo notas anuladas en customer_sales
        $returnsQuery = $companyId !== null
            ? \App\Returns::withoutGlobalScope('company')->where('returns.company_id', $companyId)
            : \App\Returns::query();

        $returnsActivos = $returnsQuery
            ->leftJoin('customer_sales as cs_ncd', 'returns.customer_sale_id', '=', 'cs_ncd.id')
            ->whereIn('returns.cuf', $cufsLimpios)
            ->where('returns.is_active', true)
            ->where(function ($q) {
                $q->whereNull('cs_ncd.id')
                  ->orWhereNull('cs_ncd.estado_factura')
                  ->orWhereRaw("UPPER(TRIM(cs_ncd.estado_factura)) != 'ANULADO'");
            })
            ->get(['returns.cuf', 'cs_ncd.nro_factura', 'cs_ncd.nro_factura_manual']);

        foreach ($returnsActivos as $ret) {
            $origCuf = trim((string) $ret->cuf);
            if ($origCuf === '') {
                continue;
            }
            if (!isset($resultado[$origCuf])) {
                $resultado[$origCuf] = ['count' => 0, 'nro_notas' => []];
            }
            $nro = $ret->nro_factura ?? $ret->nro_factura_manual;
            if ($nro !== null && $nro !== '' && !in_array($nro, $resultado[$origCuf]['nro_notas'])) {
                $resultado[$origCuf]['nro_notas'][] = $nro;
            }
            if ($resultado[$origCuf]['count'] === 0) {
                $resultado[$origCuf]['count'] = 1;
            }
        }

        return $resultado;
    }

    /**
     * Obtiene la descripción del motivo de anulación desde SIAT
     */
    private function obtenerDescripcionMotivo($codigo_motivo)
    {
        try {
            $motivo = \App\SiatParametricaVario::where('tipo_clasificador', 'motivoAnulacion')
                ->where('codigo_clasificador', $codigo_motivo)
                ->first();
            return $motivo ? $motivo->descripcion : null;
        } catch (\Exception $e) {
            return null;
        }
    }
    
    /**
     * Obtiene el número de teléfono del cliente por sale_id
     */
    public function getCustomerPhone(Request $request)
    {
        try {
            $sale_id = $request->input('sale_id');
            $sale = Sale::find($sale_id);
            
            if ($sale && $sale->customer_id) {
                $customer = Customer::find($sale->customer_id);
                if ($customer && $customer->phone_number) {
                    return response()->json([
                        'success' => true,
                        'phone' => $customer->phone_number
                    ]);
                }
            }
            
            return response()->json([
                'success' => false,
                'message' => 'No se encontró número de teléfono'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Obtiene el número de teléfono del cliente por CUF
     */
    public function getCustomerPhoneByCuf(Request $request)
    {
        try {
            $cuf = trim((string) $request->input('cuf'));
            $customer_sale = CustomerSale::where('cuf', $cuf)->first();
            $phone = null;
            $email = null;

            if ($customer_sale) {
                $email = !empty($customer_sale->email) ? trim((string) $customer_sale->email) : null;
                $sale = Sale::find($customer_sale->sale_id);
                if ($sale && $sale->customer_id) {
                    $customer = Customer::find($sale->customer_id);
                    if ($customer) {
                        if (!empty($customer->phone_number)) {
                            $phone = $customer->phone_number;
                        }
                        if (empty($email) && !empty($customer->email)) {
                            $email = trim((string) $customer->email);
                        }
                    }
                }
            }

            if (empty($email) && $cuf !== '') {
                $facturaSiat = $this->getFacturaData($cuf);
                if (is_array($facturaSiat)) {
                    $email = $facturaSiat['email']
                        ?? $facturaSiat['correo']
                        ?? $facturaSiat['correoElectronico']
                        ?? null;
                    if (is_string($email)) {
                        $email = trim($email);
                    }
                }
            }

            if ($phone || $email) {
                return response()->json([
                    'success' => true,
                    'phone' => $phone,
                    'email' => $email,
                ]);
            }

            return response()->json([
                'success' => false,
                'phone' => null,
                'email' => null,
                'message' => 'No se encontró teléfono ni correo del cliente'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    public function reenviarVentaFacturada(Request $request)
    {
        $data = $request->all();
        /*$v = Validator::make($data, [
            'telefono' => 'exclude_unless:correo,nullable|numeric|digits:8',
            'correo' => 'exclude_unless:telefono,nullable|email'
        ]);
        if ($v->fails()) {
            log::info("Response Front => " . $v->errors());
            return redirect()->back()->withErrors($v->errors());
        }*/
        $cuf_factura_id = $data['cuf_factura_id'];
        $correo = $data['correo'];
        $telefono = $data['telefono'];
        $respuesta = $this->reenviarFactura($cuf_factura_id, $correo, $telefono); // SiatTrait
        log::info("Response Front => " . json_encode($respuesta));
        /*if ($respuesta['estado'] == true)
            return $respuesta;
        else
            return redirect()->back();*/
        return $respuesta;
    }


    public function getEstadoVentaFacturadaObject($venta_facturada)
    {
        $tipo_factura_lookup = [
            1 => 'COM-VEN',
            2 => 'ALQ',
            13 => 'SERV',
        ];

        $estado_factura = " ";
        if (!empty($venta_facturada)) {
            if ($venta_facturada->estado_factura === 'ANULADO') {
                $estado_factura .= ' <span class="badge badge-secondary" title="Sin facturar"><i class="fa fa-exclamation-circle"></i> SIN FACTURA</span>';
                return $estado_factura;
            }

            if ($venta_facturada->estado_factura != null) {
                $tipo_factura = $tipo_factura_lookup[$venta_facturada->codigo_documento_sector ?? 1] ?? 'COM-VEN';
                if ($venta_facturada->nro_factura != null) {
                    $texto_factura = '[FACT-' . $tipo_factura . '#' . $venta_facturada->nro_factura . '|' . $venta_facturada->estado_factura . ']';
                    $estado_factura .= $texto_factura;
                } else {
                    $texto_factura = '[FACT-' . '<div class="badge badge-info">Manual</div>' . '-' . $tipo_factura . '#' . ($venta_facturada->nro_factura_manual ?? '') . ' |' . $venta_facturada->estado_factura . ']';
                    $estado_factura .= $texto_factura;
                }
            }
        }
        return $estado_factura;
    }

    // Devuelve texto label descripción de la venta 
    public function getEstadoVentaFacturada($sale_id)
    {
        $tipo_factura_lookup = [
            1 => 'COM-VEN',
            2 => 'ALQ',
            13 => 'SERV',
        ];

        $pos_setting       = PosSetting::latest()->first();
        $cufd_centralizado = !empty($pos_setting) && !empty($pos_setting->cufd_centralizado);

        $estado_factura = " ";
        $venta_facturada = CustomerSale::where('sale_id', $sale_id)->first();
        if (!empty($venta_facturada)) {
            // Si la factura fue ANULADA, mostrarla exactamente como "SIN FACTURA"
            if ($venta_facturada->estado_factura === 'ANULADO') {
                $estado_factura .= ' <span class="badge badge-secondary" title="Sin facturar"><i class="fa fa-exclamation-circle"></i> SIN FACTURA</span>';
                return $estado_factura;
            }

            if ($venta_facturada->estado_factura != null) {
                $tipo_factura = $tipo_factura_lookup[$venta_facturada->codigo_documento_sector ?? 1] ?? 'COM-VEN';
                if ($venta_facturada->nro_factura != null) {
                    $texto_factura = '[FACT-' . $tipo_factura . '#' . $venta_facturada->nro_factura . '|' . $venta_facturada->estado_factura . ']';
                    $estado_factura .= $texto_factura;
                } else {
                    $texto_factura = '[FACT-' . '<div class="badge badge-info">Manual</div>' . '-' . $tipo_factura . '#' . ($venta_facturada->nro_factura_manual ?? '') . ' |' . $venta_facturada->estado_factura . ']';
                    $estado_factura .= $texto_factura;
                }
            }
        }
        return $estado_factura;
    }

    // llama a funcion SiatTrait, true o false, si están correcto la conexión.
    public function getEstadoServiciosSiat()
    {
        return $this->verificarServiciosSiat(); // SiatTrait
    }

    // Funcion para determinar el estado de contingencia de determinado Biller
    public function estadoContingenciaPuntoVenta($biller_id)
    {
        $data_biller = Biller::select('id', 'sucursal', 'punto_venta_siat')->where('id', $biller_id)->first();
        if (!$data_biller) {
            return false;
        }

        $data_p_venta = SiatPuntoVenta::select('id', 'modo_contingencia')->where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();

        if (!$data_p_venta) {
            return false;
        }

        // La bandera modo_contingencia es la fuente de verdad.
        // ControlContingencia solo se usa para enviar paquetes, no para determinar el modo.
        return (bool) $data_p_venta->modo_contingencia;
    }

    /**
     * Cambia directamente el modo_contingencia del punto de venta en la BD.
     * El switch Online/Offline del POS llama a este endpoint.
     * @param  Request $request  { modo: true|false }
     * @param  int     $biller_id
     */
    public function toggleModoContingencia(Request $request, $biller_id)
    {
        try {
            $data_biller = Biller::select('id', 'sucursal', 'punto_venta_siat')->where('id', $biller_id)->first();
            if (!$data_biller) {
                return response()->json(['estado' => false, 'mensaje' => 'No se encontró el facturador.']);
            }

            $modoOffline = filter_var($request->input('modo', false), FILTER_VALIDATE_BOOLEAN);

            $data_p_venta = SiatPuntoVenta::where([
                'sucursal' => $data_biller->sucursal,
                'codigo_punto_venta' => $data_biller->punto_venta_siat,
            ])->first();

            if (!$data_p_venta) {
                return response()->json(['estado' => false, 'mensaje' => 'No se encontró el punto de venta SIAT.']);
            }

            $data_p_venta->modo_contingencia = $modoOffline;
            $data_p_venta->usuario_alta = Auth::id();
            $data_p_venta->save();

            $modo = $modoOffline ? 'Offline (Contingencia)' : 'Online';
            try {
                Log::info("toggleModoContingencia: Biller {$biller_id} => {$modo}");
            } catch (\Throwable $e) {}

            return response()->json([
                'estado' => true,
                'modo_contingencia' => $modoOffline,
                'mensaje' => "Modo cambiado a {$modo}.",
            ]);
        } catch (\Throwable $th) {
            try {
                Log::error('toggleModoContingencia error: ' . $th->getMessage());
            } catch (\Throwable $e) {}
            return response()->json(['estado' => false, 'mensaje' => 'Error al cambiar el modo: ' . $th->getMessage()]);
        }
    }

    public function activarModoContingenciaPOS(Request $request, $biller_id)
    {
        try {
            $data_biller = Biller::select('id', 'sucursal', 'punto_venta_siat')->where('id', $biller_id)->first();
            if (!$data_biller) {
                return array('estado' => false, 'mensaje' => 'No se encontró el punto de venta seleccionado.');
            }

            $data_p_venta = SiatPuntoVenta::where([
                'sucursal' => $data_biller->sucursal,
                'codigo_punto_venta' => $data_biller->punto_venta_siat
            ])->first();

            if (!$data_p_venta) {
                return array('estado' => false, 'mensaje' => 'No se encontró la configuración SIAT del punto de venta.');
            }

            $control_activo = ControlContingencia::where([
                'sucursal' => $data_biller->sucursal,
                'codigo_punto_venta' => $data_biller->punto_venta_siat,
                'estado' => 'EN_PROCESO',
            ])->first();

            if (!$control_activo) {
                $codigo_documento_sector = (int) $request->input('codigo_documento_sector', 1);
                if (!in_array($codigo_documento_sector, [1, 2, 13])) {
                    $codigo_documento_sector = 1;
                }

                $tipo_factura_lookup = [
                    1 => 'compra-venta',
                    2 => 'alquiler',
                    13 => 'servicio-basico',
                ];
                $tipo_factura = $tipo_factura_lookup[$codigo_documento_sector];

                $codigo_evento = (int) $request->input('codigo_evento', 4);
                $descripcion_evento = SiatParametricaVario::where('tipo_clasificador', 'eventosSignificativos')
                    ->where('codigo_clasificador', $codigo_evento)
                    ->value('descripcion');

                if (!$descripcion_evento) {
                    $codigo_evento = 4;
                    $descripcion_evento = SiatParametricaVario::where('tipo_clasificador', 'eventosSignificativos')
                        ->where('codigo_clasificador', $codigo_evento)
                        ->value('descripcion');
                }

                $data_siat_cufd = SiatCufd::where('sucursal', $data_biller->sucursal)
                    ->where('codigo_punto_venta', $data_biller->punto_venta_siat)
                    ->where('estado', true)
                    ->orderBy('fecha_registro', 'desc')
                    ->first();

                if (!$data_siat_cufd) {
                    return array('estado' => false, 'mensaje' => 'No existe CUFD vigente para activar contingencia.');
                }

                ControlContingencia::create([
                    'cuis' => $data_p_venta->codigo_cuis,
                    'sucursal' => $data_biller->sucursal,
                    'codigo_punto_venta' => $data_biller->punto_venta_siat,
                    'tipo_factura' => $tipo_factura,
                    'codigo_documento_sector' => $codigo_documento_sector,
                    'codigo_evento' => $codigo_evento,
                    'descripcion' => $codigo_evento . ' - ' . ($descripcion_evento ?: 'ACTIVACION AUTOMATICA DESDE POS'),
                    'fecha_inicio_evento' => Carbon::now()->format('Y-m-d H:i:s'),
                    'cufd_evento' => $data_siat_cufd->codigo_cufd,
                    'estado' => 'EN_PROCESO',
                    'usuario_modificacion' => Auth::id(),
                    'cantidad_paquetes' => 0,
                ]);
            }

            $data_p_venta->usuario_alta = Auth::id();
            $data_p_venta->modo_contingencia = true;
            $data_p_venta->save();

            return array('estado' => true, 'mensaje' => 'Modo contingencia activado correctamente desde POS.');
        } catch (\Throwable $th) {
            Log::warning('Error activarModoContingenciaPOS => ' . $th->getMessage());
            return array('estado' => false, 'mensaje' => 'No se pudo activar el modo contingencia desde POS.');
        }
    }

    // Función para imprimir la factura de una venta determinada por ID, renderizada en una vista
    public function getFactura($venta_id)
    {
        if (empty(session('token_siat')) || !session('auth_siat', false)) {
            try {
                $this->getToken();
            } catch (\Throwable $e) {}
        }
        $data = $this->getImprimirFactura($venta_id); //SIAT Trait

        if (request()->boolean('embed') || request()->boolean('raw') || request()->boolean('pdf')) {
            if (!empty($data['bytes'])) {
                $customer_sale = CustomerSale::where('sale_id', $venta_id)->first();
                $nro = $customer_sale->nro_factura ?? $venta_id;
                $filename = 'Factura-' . $nro . '.pdf';
                $pdfContent = base64_decode($data['bytes']);

                return response($pdfContent, 200)
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'inline; filename="' . $filename . '"')
                    ->header('X-Frame-Options', 'SAMEORIGIN')
                    ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
                    ->header('Pragma', 'no-cache')
                    ->header('Expires', '0');
            }
        }

        return view('sale.impresion-factura', compact('data'));
    }

    // retorna la venta facturada en formato de bytes
    public function getBytesFactura($venta_id)
    {
        $data = $this->getImprimirFactura($venta_id); //SIAT Trait

        return $data;
    }

    /**
     * Descarga directa del PDF de la factura (para WhatsApp)
     * Devuelve el PDF como archivo binario, no como HTML
     */
    public function downloadFacturaPdf($venta_id)
    {
        try {
            // Comprobar que exista un registro de facturación (CustomerSale) para esta venta
            $customer_sale = CustomerSale::where('sale_id', $venta_id)->first();
            if (!$customer_sale) {
                return response()->json(['status' => false, 'message' => 'Factura no encontrada / no generada'], 404);
            }

            // Obtener los bytes del PDF
            $data = $this->getImprimirFactura($venta_id); //SIAT Trait
            
            if (!isset($data['bytes']) || empty($data['bytes'])) {
                return response()->json(['status' => false, 'message' => 'No se pudo generar el PDF de la factura'], 500);
            }

            // Decodificar el base64
            $pdfContent = base64_decode($data['bytes']);
            
            // Nombre del archivo
            $filename = 'Factura-' . $customer_sale->nro_factura . '.pdf';

            // Devolver el PDF directamente
            return response($pdfContent, 200)
                ->header('Content-Type', 'application/pdf')
                ->header('Content-Disposition', 'inline; filename="' . $filename . '"')
                ->header('Cache-Control', 'public, must-revalidate, max-age=0')
                ->header('Pragma', 'public')
                ->header('Expires', 'Sat, 26 Jul 1997 05:00:00 GMT')
                ->header('Last-Modified', gmdate('D, d M Y H:i:s') . ' GMT');
                
        } catch (\Exception $e) {
            Log::error('Error al descargar PDF de factura', [
                'venta_id' => $venta_id,
                'error' => $e->getMessage()
            ]);
            
            return response()->json([
                'status' => false, 
                'message' => 'Error al generar el PDF: ' . $e->getMessage()
            ], 500);
        }
    }

    // determinar si la hora de la venta son las 23:30 o más para renovar el cufd
    // restricción: modo contingencia desactivado
    public function getEstadoCufd($biller_id)
    {
        $data_biller = Biller::select('id', 'sucursal', 'punto_venta_siat')->where('id', $biller_id)->first();
        $data_p_venta = SiatPuntoVenta::select('modo_contingencia', 'sucursal', 'codigo_punto_venta', 'codigo_cuis')->where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();

        if ($data_p_venta->modo_contingencia == true) {
            return true;
        }

        if ($this->estaVigenteCUFD($data_p_venta)) { //verifica si está vigente boolean
            Log::info("CUFD esta vigente para PV: " . $data_p_venta->codigo_punto_venta);
            return true;
        } else {
            $this->taskRenovarCUFD($data_p_venta);
            return true;
        }
    }

    // Permite buscar en la BD si existe alguna coincidencia cuando se digita valor_documento en el POS
    public function searchNit(Request $request)
    {
        if ($request->ajax()) {
            $query = trim($request->get('query', ''));
            if ($query === '') {
                return response()->json([
                    'table_data' => [],
                    'total_data' => 0,
                    'is_exact'   => false,
                ]);
            }

            $companyId = Auth::check() ? Auth::user()->company_id : (session('company_id') ?? null);

            // 1. Buscar coincidencia exacta en la última factura emitida (customer_sales)
            $exactSale = \DB::table('customer_sales')
                ->when($companyId, function ($q) use ($companyId) {
                    $q->where('company_id', $companyId);
                })
                ->where('valor_documento', $query)
                ->whereNotNull('valor_documento')
                ->where('valor_documento', '!=', '')
                ->where('valor_documento', '!=', '0')
                ->orderBy('id', 'desc')
                ->first(['tipo_documento', 'valor_documento', 'complemento_documento', 'razon_social', 'email']);

            // 2. Buscar coincidencia exacta en customer_nit
            $exactNit = \DB::table('customer_nit')
                ->when($companyId, function ($q) use ($companyId) {
                    $q->where('company_id', $companyId);
                })
                ->where('valor_documento', $query)
                ->orderBy('id', 'desc')
                ->first(['tipo_documento', 'valor_documento', 'complemento_documento', 'razon_social', 'email']);

            if ($exactSale || $exactNit) {
                // Preferir los datos de la última factura si existen; si no, customer_nit
                $selected = $exactSale ? (object)(array)$exactSale : (object)(array)$exactNit;

                // Si en customer_sales no había email pero sí en customer_nit, completar
                if (empty($selected->email) && $exactNit && !empty($exactNit->email)) {
                    $selected->email = trim($exactNit->email);
                }

                // Si la razón social de la última factura es genérica ("Clientes Varios") o customer_nit tiene un nombre más completo, usar customer_nit
                if ($exactNit && !empty($exactNit->razon_social)) {
                    $nitRazon = trim($exactNit->razon_social);
                    $currRazon = trim($selected->razon_social ?? '');
                    if (empty($currRazon) || stripos($currRazon, 'Clientes Varios') !== false || mb_strlen($nitRazon) > mb_strlen($currRazon)) {
                        $selected->razon_social = $nitRazon;
                    }
                }

                if (!empty($selected->razon_social)) {
                    $selected->razon_social = trim($selected->razon_social);
                }
                if (!empty($selected->email)) {
                    $selected->email = trim($selected->email);
                }

                return response()->json([
                    'table_data' => [$selected],
                    'total_data' => 1,
                    'is_exact'   => true,
                ]);
            }

            // 3. Si no hay coincidencia exacta, buscar sugerencias por coincidencia parcial (LIKE)
            $salesMatches = \DB::table('customer_sales')
                ->when($companyId, function ($q) use ($companyId) {
                    $q->where('company_id', $companyId);
                })
                ->where('valor_documento', 'like', '%' . $query . '%')
                ->whereNotNull('valor_documento')
                ->where('valor_documento', '!=', '')
                ->where('valor_documento', '!=', '0')
                ->orderBy('id', 'desc')
                ->limit(25)
                ->get(['tipo_documento', 'valor_documento', 'complemento_documento', 'razon_social', 'email']);

            $nitMatches = \DB::table('customer_nit')
                ->when($companyId, function ($q) use ($companyId) {
                    $q->where('company_id', $companyId);
                })
                ->where('valor_documento', 'like', '%' . $query . '%')
                ->orderBy('id', 'desc')
                ->limit(25)
                ->get(['tipo_documento', 'valor_documento', 'complemento_documento', 'razon_social', 'email']);

            // Combinar y deduplicar por valor_documento priorizando la razón social más completa y última factura
            $combined = collect();
            foreach ($salesMatches as $item) {
                $obj = (object)(array)$item;
                $obj->razon_social = trim($obj->razon_social ?? '');
                $obj->email = trim($obj->email ?? '');
                if (!$combined->has($item->valor_documento)) {
                    $combined->put($item->valor_documento, $obj);
                }
            }
            foreach ($nitMatches as $item) {
                $obj = (object)(array)$item;
                $obj->razon_social = trim($obj->razon_social ?? '');
                $obj->email = trim($obj->email ?? '');
                if (!$combined->has($item->valor_documento)) {
                    $combined->put($item->valor_documento, $obj);
                } else {
                    $existing = $combined->get($item->valor_documento);
                    if (empty($existing->email) && !empty($obj->email)) {
                        $existing->email = $obj->email;
                    }
                    if (empty($existing->razon_social) || stripos($existing->razon_social, 'Clientes Varios') !== false || mb_strlen($obj->razon_social) > mb_strlen($existing->razon_social)) {
                        $existing->razon_social = $obj->razon_social;
                    }
                }
            }

            $tableData = $combined->values()->take(15)->all();
            $totalRow = count($tableData);

            return response()->json([
                'table_data' => $tableData,
                'total_data' => $totalRow,
                'is_exact'   => false,
            ]);
        }
    }

    public function getMotivoAnulacion()
    {
        $companyId = Auth::user()->company_id ?? 0;
        $lista_motivo_anulacion = \Cache::remember('motivos_anulacion_comp_' . $companyId, 86400, function () {
            $query = SiatParametricaVario::where('tipo_clasificador', 'motivoAnulacion');
            if (\Schema::hasColumn('siat_parametricas_varios', 'company_id') && auth()->check()) {
                $hasCompanyData = (clone $query)->where('company_id', auth()->user()->company_id)->exists();
                if ($hasCompanyData) {
                    $query->where('company_id', auth()->user()->company_id);
                }
            } elseif (\Schema::hasColumn('siat_parametricas_varios', 'id_empresa') && auth()->check()) {
                $hasCompanyData = (clone $query)->where('id_empresa', auth()->user()->company_id)->exists();
                if ($hasCompanyData) {
                    $query->where('id_empresa', auth()->user()->company_id);
                }
            }
            return $query->select('codigo_clasificador', 'descripcion')
                ->groupBy('codigo_clasificador', 'descripcion')
                ->orderBy('codigo_clasificador', 'asc')
                ->get();
        });
        return $lista_motivo_anulacion;
    }

    // Consultar que tipo de evento de contingencia posee el punto de venta
    public function getTipoEventoContingenciaPuntoVenta($biller_id)
    {
        $data_biller = Biller::where('id', $biller_id)->first();

        $data_contingencia = ControlContingencia::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat,
            'estado' => 'EN_PROCESO'
        ])->first();

        if ($data_contingencia) {
            return $data_contingencia->codigo_evento;
        } else {
            return 0;
        }
    }

    // El nro de factura coincide con el correlativo del CAFC, true o false
    public function consultaNroFacturaManual(Request $request)
    {
        $data = $request->all();
        $nro_factura = $data['nro_factura_manual'];
        $biller_id = $data['biller_id'];
        $nro_documento_sector = $data['nro_documento_sector'];

        $data_biller = Biller::where('id', $biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where('codigo_punto_venta', $data_biller->punto_venta_siat)->first();
        $data_credencial = CredencialCafc::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('codigo_documento_sector', $nro_documento_sector)->where('is_active', true)->first();

        if ($data_credencial->correlativo_factura == $nro_factura) {
            return true;
        }
        return false;
    }

    // Se consulta la fecha y hora de la última venta manual realizada
    public function consultaFechaManualCafc(Request $request)
    {
        $data = $request->all();

        $biller_id = $data['biller_id'];
        $nro_documento_sector = $data['nro_documento_sector'];

        $data_biller = Biller::where('id', $biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where('codigo_punto_venta', $data_biller->punto_venta_siat)->first();
        $data_credencial = CredencialCafc::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('codigo_documento_sector', $nro_documento_sector)->where('is_active', true)->first();

        // obtenemos el numero correlativo anterior
        $nro_correlativo_anterior = ($data_credencial->correlativo_factura - 1);
        // lo buscamos en customer_sales
        $data_customer_sale = CustomerSale::where('nro_factura_manual', $nro_correlativo_anterior)
            ->where('codigo_documento_sector', $nro_documento_sector)
            ->first();
        // la fecha de inicio de la contingencia
        $data_contingencia = ControlContingencia::where('sucursal', $data_p_venta->sucursal)
            ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
            ->where('codigo_documento_sector', $nro_documento_sector)
            ->where('estado', 'EN_PROCESO')
            ->first();

        if ($data_customer_sale != null) {
            if ($data_customer_sale->fecha_manual != null) {
                if ($data_customer_sale->fecha_manual > $data_contingencia->fecha_inicio_evento) {
                    return $data_customer_sale->fecha_manual;
                }
            }
        }
        return $data_contingencia->fecha_inicio_evento;
    }


    // Obtiene los puntos de ventas pertenecientes a determinada sucursal
    public function getPuntoVentaxSucursal($sucursal)
    {
        $sucursalCode = $this->resolveSucursalCode($sucursal);

        if ($sucursalCode === null) {
            return response()->json([]);
        }

        // Buscar puntos de venta locales
        $query = SiatPuntoVenta::query();
        if ($sucursalCode === 0) {
            $query->where(function ($q) {
                $q->where('sucursal', 0)->orWhereNull('sucursal');
            });
        } else {
            $query->where('sucursal', $sucursalCode);
        }

        $puntos_ventas = (clone $query)->where('is_active', true)
            ->orderBy('codigo_punto_venta', 'asc')
            ->get();

        if ($puntos_ventas->isEmpty()) {
            $puntos_ventas = (clone $query)
                ->orderBy('codigo_punto_venta', 'asc')
                ->get();
        }

        // Si aún no hay registros locales, intentar sincronizar con SIAT
        if ($puntos_ventas->isEmpty()) {
            try {
                $siat_pvs = $this->getPuntosVentaDesdeSiatApi($sucursalCode);
                if ($siat_pvs && !$siat_pvs->isEmpty()) {
                    $puntos_ventas = $siat_pvs;
                }
            } catch (\Throwable $e) {
                \Log::warning("getPuntoVentaxSucursal: No se pudo sincronizar desde SIAT: " . $e->getMessage());
            }
        }

        // Asegurar que siempre esté el Punto de Venta 0 (Casa Matriz / Principal)
        $hasPunto0 = $puntos_ventas->contains(function ($pv) {
            return (string) $pv->codigo_punto_venta === '0' || (int) $pv->codigo_punto_venta === 0;
        });

        if (!$hasPunto0) {
            $punto0Query = SiatPuntoVenta::where(function ($q) {
                $q->where('codigo_punto_venta', 0)->orWhere('codigo_punto_venta', '0');
            });
            if ($sucursalCode === 0) {
                $punto0Query->where(function ($q) {
                    $q->where('sucursal', 0)->orWhereNull('sucursal');
                });
            } else {
                $punto0Query->where('sucursal', $sucursalCode);
            }
            $punto0 = $punto0Query->first();

            if (!$punto0) {
                try {
                    $punto0 = SiatPuntoVenta::create([
                        'codigo_punto_venta' => 0,
                        'nombre_punto_venta' => 'Punto de Venta Principal (0)',
                        'descripcion' => 'Punto de Venta Principal',
                        'tipo_punto_venta' => 0,
                        'sucursal' => $sucursalCode,
                        'codigo_cuis' => 'CUIS-PENDIENTE',
                        'fecha_vigencia_cuis' => date('Y-m-d H:i:s'),
                        'is_siat' => true,
                        'is_active' => true,
                        'usuario_alta' => Auth::user() ? Auth::user()->id : 1,
                    ]);
                } catch (\Throwable $e) {
                    \Log::warning("getPuntoVentaxSucursal: Error al crear punto 0: " . $e->getMessage());
                    $punto0 = (object) [
                        'codigo_punto_venta' => 0,
                        'nombre_punto_venta' => 'Punto de Venta Principal (0)',
                        'sucursal' => $sucursalCode,
                        'codigo_cuis' => 'CUIS-PENDIENTE'
                    ];
                }
            }

            if ($punto0) {
                $puntos_ventas = $puntos_ventas->prepend($punto0);
            }
        }

        return response()->json($puntos_ventas->values());
    }

    public function getCorreoBiller($biller_id)
    {
        $data_biller = Biller::where('id', $biller_id)->first();

        return $data_biller->email;
    }

    public function libroVentas()
    {
        $user = Auth::user();
        $role = ($user && $user->role_id) ? Role::find($user->role_id) : null;
        $permissions = is_array(session('permissions')) ? session('permissions') : [];
        $is_admin = $user && ($user->role_id <= 2 || ($role && in_array(strtolower($role->name ?? ''), ['admin', 'superadmin', 'administrador', 'propietario', 'owner'])));
        $hasPermission = $is_admin || in_array('sales-list-booksale', $permissions) || ($role && method_exists($role, 'hasPermissionTo') && $role->hasPermissionTo('sales-list-booksale'));

        if ($hasPermission) {
            $fecha_actual = date('Y-m-d');
            $data_biller = null;
            if ($user && $user->biller_id) {
                $data_biller = Biller::find($user->biller_id);
            }
            if (!$data_biller) {
                $data_biller = Biller::where('is_active', true)->first() ?: Biller::first();
            }
            if ($data_biller == null) {
                $data_biller = (object)['sucursal' => 0, 'punto_venta_siat' => 0];
            }
            $data_p_venta = SiatPuntoVenta::select('codigo_punto_venta', 'nombre_punto_venta')
                ->where('sucursal', $data_biller->sucursal ?? 0)
                ->orderBy('codigo_punto_venta', 'asc')
                ->get();

            if ($data_p_venta->isEmpty()) {
                $punto0 = SiatPuntoVenta::select('codigo_punto_venta', 'nombre_punto_venta')
                    ->where(function ($q) {
                        $q->where('codigo_punto_venta', 0)->orWhere('codigo_punto_venta', '0');
                    })->first();
                if ($punto0) {
                    $data_p_venta = collect([$punto0]);
                } else {
                    $data_p_venta = collect([(object)[
                        'codigo_punto_venta' => 0,
                        'nombre_punto_venta' => 'Punto de Venta Principal (0)'
                    ]]);
                }
            }

            // Asegurar que punto_venta_siat corresponda a uno existente en la lista
            $availablePvs = $data_p_venta->pluck('codigo_punto_venta')->map(function ($val) {
                return (string)$val;
            })->toArray();
            if (!in_array((string)($data_biller->punto_venta_siat ?? ''), $availablePvs)) {
                $data_biller->punto_venta_siat = $data_p_venta->first()->codigo_punto_venta ?? 0;
            }

            $usuarios = User::select('id', 'name')->where('is_active', true)->get();
            $sucursales = SiatSucursal::select('sucursal', 'nombre')->where('estado', true)->get();
            $all_permission = !empty($permissions) ? $permissions : ['sales-list-booksale'];

            return view('sale.sales-book', compact('all_permission', 'fecha_actual', 'sucursales', 'data_biller', 'data_p_venta', 'usuarios', 'is_admin'));
        } else {
            return redirect()->back()->with('not_permitted', 'Lo siento! Usted no tiene acceso a este modulo');
        }
    }

    public function listBooksales(Request $request)
    {
        try {
            $user = Auth::user();
            $role = ($user && $user->role_id) ? Role::find($user->role_id) : null;
            $permissions = is_array(session('permissions')) ? session('permissions') : [];
            $is_admin = $user && ($user->role_id <= 2 || ($role && in_array(strtolower($role->name ?? ''), ['admin', 'superadmin', 'administrador', 'propietario', 'owner'])));
            $canDelete = $is_admin
                || in_array('sales-delete', $permissions)
                || ($role && method_exists($role, 'hasPermissionTo') && $role->hasPermissionTo('sales-delete'));

            $list_invoices = collect();
            $columns = array(
                0 => 'numeroFactura'
            );

            $data = $request->all();
            
            // Validar datos requeridos
            if (!isset($data['fechaInc']) || !isset($data['fechaFin'])) {
                return response()->json([
                    "draw" => intval($request->input('draw', 1)),
                    "recordsTotal" => 0,
                    "recordsFiltered" => 0,
                    "data" => [],
                    "error" => "Fechas requeridas"
                ]);
            }
            
            $dataFilter['numeroFactura'] = 0;
            $dataFilter['documentoSector'] = isset($data['documentoSector']) ? $data['documentoSector'] : '1';
            $dataFilter['fechaInc'] = $data['fechaInc'];
            $dataFilter['fechaFin'] = $data['fechaFin'];
            $dataFilter['opcion'] = isset($data['opcion']) ? $data['opcion'] : 'razonSocial';
            $dataFilter['puntoVenta'] = isset($data['puntoVenta']) ? $data['puntoVenta'] : '0';
            $dataFilter['sucursal'] = isset($data['sucursal']) ? $data['sucursal'] : '0';
            $dataFilter['estadoFactura'] = isset($data['estado']) ? $data['estado'] : 'T';
            if ($request->input('start') > 9) {
                $dataFilter['pagina'] = substr($request->input('start'), 0, -1);
            } else {
                $dataFilter['pagina'] = $request->input('start');
            }
            $dataFilter['fila'] = $request->input('length', 10);
            $dataFilter['valor'] = $data['valor'] ?? "";
            $dataFilter['cuf'] = "";
            
            $list_facturas = $this->buscarFacturasxLibro($dataFilter); // SiatTrait
        
        Log::info('Respuesta recibida de buscarFacturasxLibro:', [
            'status' => isset($list_facturas['status']) ? $list_facturas['status'] : 'no definido',
            'tiene_facturas' => isset($list_facturas['facturas']),
            'cantidad_facturas' => isset($list_facturas['facturas']) ? count($list_facturas['facturas']) : 0,
            'total' => isset($list_facturas['total']) ? $list_facturas['total'] : 0,
            'mensaje' => isset($list_facturas['mensaje']) ? $list_facturas['mensaje'] : 'sin mensaje'
        ]);
        
        // Manejo de errores del API
        if (!isset($list_facturas['status']) || $list_facturas['status'] == false) {
            $errorMsg = isset($list_facturas['mensaje']) ? $list_facturas['mensaje'] : 'Error al consultar facturas';
            Log::warning('Error en buscarFacturasxLibro: ' . $errorMsg);
            
            $json_data = array(
                "draw" => intval($request->input('draw')),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => [],
                "error" => $errorMsg
            );
            return response()->json($json_data);
        }
        
        // Verificar que existan facturas
        if (!isset($list_facturas['facturas']) || !is_array($list_facturas['facturas'])) {
            Log::warning('Respuesta sin facturas válidas');
            $json_data = array(
                "draw" => intval($request->input('draw')),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => []
            );
            return response()->json($json_data);
        }
        
        $list_size = isset($list_facturas['total']) ? $list_facturas['total'] : 0;
        Session::put('total_fila', $list_size);
        
        $list_facturas = $list_facturas['facturas'];
        $totalFiltered = $list_size;
        
        Log::info("Total facturas encontradas: " . count($list_facturas));

        $cufsPagina = [];
        foreach ($list_facturas as $itemFactura) {
            if (!empty($itemFactura['cuf']) && (int)($itemFactura['codigoDocumentoSector'] ?? 1) !== 24) {
                $cufsPagina[] = $itemFactura['cuf'];
            }
        }
        $ncdPorCuf = $this->obtenerNotasCreditoDebitoActivasPorCuf($cufsPagina, $user ? $user->company_id : null);
        
        for ($i = 0; $i < count($list_facturas); $i++) {
            if (isset($list_facturas[$i])) {
                $rawEstado = trim((string)($list_facturas[$i]['estado'] ?? ''));
                $estadoUpper = strtoupper($rawEstado);
                $codigoRecepcionRaw = trim((string)($list_facturas[$i]['codigo_recepcion'] ?? ''));
                $codigoRecepcionUpper = strtoupper($codigoRecepcionRaw);

                $rawOnline = $list_facturas[$i]['online'] ?? null;
                $isOnline = ($rawOnline === null)
                    ? ($codigoRecepcionUpper !== 'CONTINGENCIA')
                    : filter_var($rawOnline, FILTER_VALIDATE_BOOLEAN);

                $esAnulada = in_array($estadoUpper, ['B', 'N']);
                $esRechazada = in_array($estadoUpper, ['P', 'R', 'R=RECHAZADA NO VALIDA', 'RECHAZADA', 'RECHAZADA NO VALIDA']);
                $esNoOperable = $esAnulada || $esRechazada;
                $esOfflinePendiente = ($estadoUpper === 'A' && !$isOnline);

                $cufActual = trim((string)($list_facturas[$i]['cuf'] ?? ''));
                $ncdInfo = ($cufActual !== '' && isset($ncdPorCuf[$cufActual])) ? $ncdPorCuf[$cufActual] : null;
                $tieneNcdVigente = !empty($ncdInfo);

                $op['options'] = '<div class="btn-group">';
                $op['options'] .= '<button type="button" class="imprimir-factura-modal btn btn-info" data-id = "' . $list_facturas[$i]['cuf'] . '" data-toggle="modal" data-target="#imprimir-factura-modal" title="Imprimir"><i class="fa fa-print"></i></button>';
                if ($list_facturas[$i]['pago'] != null && !$esNoOperable) {
                    $op['options'] .= '<button type="button" class="revertir-factura-modal btn btn-secondary" style="background-color: darkorange;" data-id = "' . $list_facturas[$i]['cuf'] . '" title="Revertir Pago"><i class="fa fa-exchange"></i></button>';
                }
                if ($canDelete && ($list_facturas[$i]['pago'] == null && !$esNoOperable)) {
                    if ($esOfflinePendiente) {
                        $op['options'] .= '<button type="button" class="btn btn-danger disabled" disabled title="No se puede anular: factura en contingencia/offline pendiente de envío y validación en SIAT."><i class="fa fa-trash"></i></button>';
                    } elseif ($tieneNcdVigente) {
                        $op['options'] .= '<button type="button" class="btn btn-danger disabled" disabled title="No se puede anular: tiene Nota de Crédito-Débito vigente (RND Nº 102100000011). Anule primero la Nota de Crédito-Débito."><i class="fa fa-trash"></i></button>';
                    } else {
                        $op['options'] .= '<button type="button" class="anular-factura-modal btn btn-danger" data-id = "' . $list_facturas[$i]['cuf'] . '" data-ptoventa = "' . $list_facturas[$i]['codigoPuntoVenta'] . '" data-sucursal = "' . $list_facturas[$i]['codigoSucursal'] . '" data-toggle="modal" data-target="#anular-factura-modal" title="Anular Factura"><i class="fa fa-trash"></i></button>';
                    }
                }
                if ($canDelete && $esAnulada) {
                    $op['options'] .= '<button type="button" class="revertir-anulacion-factura-modal btn btn-primary" data-id = "' . $list_facturas[$i]['cuf'] . '" data-ptoventa = "' . $list_facturas[$i]['codigoPuntoVenta'] . '" data-sucursal = "' . $list_facturas[$i]['codigoSucursal'] . '" data-docsector = "' . ($list_facturas[$i]['codigoDocumentoSector'] ?? 1) . '" title="Revertir Anulación"><i class="fa fa-undo"></i></button>';
                }
                if (!$esNoOperable && ($list_facturas[$i]['codigoDocumentoSector'] ?? 1) != 24) {
                    $op['options'] .= '<button type="button" class="emitir-nota-credito-debito-btn btn btn-dark" style="background-color: #6f42c1; border-color: #6f42c1; color: white;" data-id = "' . $list_facturas[$i]['cuf'] . '" title="Emitir Nota de Crédito/Débito SIAT"><i class="fa fa-undo"></i></button>';
                }
                if ($cufActual !== '') {
                    $urlQr = trim((string) ($list_facturas[$i]['ulr_qr'] ?? $list_facturas[$i]['url_qr'] ?? ''));
                    $op['options'] .= '<button type="button" class="consultar-estado-factura-btn btn btn-secondary" style="background-color: #343a40; border-color: #343a40; color: white;" data-id = "' . $cufActual . '" data-ptoventa = "' . $list_facturas[$i]['codigoPuntoVenta'] . '" data-sucursal = "' . $list_facturas[$i]['codigoSucursal'] . '" data-urlqr = "' . e($urlQr) . '" title="Consultar Estado en SIAT"><i class="fa fa-search"></i></button>';
                }
                $op['options'] .= '<button type="button" class="reenviar-factura-modal btn btn-success" data-id = "' . $list_facturas[$i]['cuf'] . '" data-toggle="modal" data-target="#reenviar-factura-modal" title="Reenviar Factura"><i class="fa fa-whatsapp"></i></button>';

                $op['options'] .= '</div>';
                $list_facturas[$i]['options'] = $op['options'];
                $razonsocial = $list_facturas[$i]['nombreRazonSocial'] . "|" . $list_facturas[$i]['codigoCliente'] . "|" . $list_facturas[$i]['numeroMedidor'];
                $list_facturas[$i]['nombreRazonSocial'] = $razonsocial;
                if ($list_facturas[$i]['codigoDocumentoSector'] == 1) {
                    $list_facturas[$i]['documentoSector'] = 'Factura Compra/Venta';
                } else if ($list_facturas[$i]['codigoDocumentoSector'] == 2) {
                    $list_facturas[$i]['documentoSector'] = 'Factura Alquiler';
                } else if ($list_facturas[$i]['codigoDocumentoSector'] == 13) {
                    $list_facturas[$i]['documentoSector'] = 'Factura Servicios Basicos';
                } else if ($list_facturas[$i]['codigoDocumentoSector'] == 24) {
                    $list_facturas[$i]['documentoSector'] = 'Nota de Credito/Debito';
                }

                if ($esAnulada) {
                    $list_facturas[$i]['estado'] = '<div class="badge badge-danger">Anulado</div>';
                } elseif ($esRechazada) {
                    $list_facturas[$i]['estado'] = '<div class="badge badge-danger" style="background-color: #dc3545; color: white;">RECHAZADA NO VALIDA</div>';
                } elseif ($estadoUpper === 'A' && !$isOnline) {
                    if ($codigoRecepcionUpper === 'CONTINGENCIA' || $codigoRecepcionUpper === 'PENDIENTE' || $codigoRecepcionUpper === '') {
                        $list_facturas[$i]['estado'] = '<div class="badge badge-warning" style="background-color: #fd7e14; color: white;" title="Sin enviar en paquete">CONTINGENCIA</div>';
                    } else {
                        $list_facturas[$i]['estado'] = '<div class="badge badge-info" style="background-color: #17a2b8; color: white;" title="Pendiente de validación SIAT (Código: ' . e($codigoRecepcionRaw) . ')">PAQUETE ENVIADO</div>';
                    }
                } elseif ($estadoUpper === 'A' && $isOnline) {
                    $list_facturas[$i]['estado'] = '<div class="badge badge-success">Activo</div>';
                }
                if ($tieneNcdVigente) {
                    $nros = $ncdInfo['nro_notas'] ?? [];
                    $nroNotasTxt = !empty($nros) ? ' (#' . implode(', #', $nros) . ')' : '';
                    $list_facturas[$i]['estado'] .= '<br><span class="badge mt-1" style="background-color: #6f42c1; color: white;" title="Tiene Nota de Crédito-Débito vigente (RND Nº 102100000011): anule primero la Nota para liberar esta factura."><i class="fa fa-file-text-o"></i> Con Nota Créd./Déb.' . $nroNotasTxt . '</span>';
                }
                $list_invoices[] = $list_facturas[$i];
            } else {
                break;
            }
        }
        $orderColumnIdx = $request->input('order.0.column', 0);
        $order = isset($columns[$orderColumnIdx]) ? $columns[$orderColumnIdx] : 'numeroFactura';
        $dir = $request->input('order.0.dir', 'asc');
        switch ($order) {
            case 'numeroFactura': {
                    if ($dir == 'asc')
                        $list_invoices = $list_invoices->sortBy('numeroFactura');
                    else
                        $list_invoices = $list_invoices->sortByDesc('numeroFactura');
                    break;
                }
        }

        $json_data = array(
            "draw" => intval($request->input('draw', 1)),
            "recordsTotal" => intval($list_size),
            "recordsFiltered" => intval($totalFiltered),
            "data" => $list_invoices->values()->all()
        );

        return response()->json($json_data);
        
        } catch (\Exception $e) {
            Log::error('Error en listBooksales: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            
            return response()->json([
                "draw" => intval($request->input('draw', 1)),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => [],
                "error" => "Error al procesar la solicitud: " . $e->getMessage()
            ], 200); // Devolver 200 para que DataTables lo procese
        }
    }

    public function getPrintFactura($cuf)
    {

        $data = $this->getImprimirFacturaCuf($cuf);
        return $data;
    }


    public function paymentFactura(Request $request)
    {
        $dataPayment = $request->all();
        $data = $this->pagarFactura($dataPayment);
        if ($data['status'] == true)
            if ($data['factura']['ESTADO'] == 'OK')
                return array('estado' => true);
            else
                return array('estado' => false);
        else
            return array('estado' => false);
    }

    public function revertirPaymentFactura(Request $request)
    {
        $dataPayment = $request->all();
        $data = $this->revertirPagoFactura($dataPayment);
        if ($data['status'] == true)
            if ($data['factura']['ESTADO'] == 'OK')
                return array('estado' => true);
            else {
                return array('estado' => false, 'mensaje' => $data['mensaje']);
            }
        else
            return array('estado' => false, 'mensaje' => $data['mensaje']);
    }

    public function getFacturaCufd($cuf)
    {
        $data = $this->getFacturaData($cuf);
        if ($data)
            return array('estado' => true, 'factura' => $data);
        else
            return array('estado' => false);
    }

    /**
     * Endpoint para exponer datos de factura por CUF.
     * Intenta primero obtener los datos desde SIAT (getFacturaData).
     * Si no hay respuesta, intenta obtener datos locales desde `customer_sales`.
     */
    public function datosFactura(Request $request)
    {
        $cuf = $request->query('cuf');
        
        Log::info('═══════════════════════════════════════════════════════');
        Log::info('📥 [datosFactura] Request recibido');
        Log::info('CUF solicitado: ' . ($cuf ?? 'NULL'));
        Log::info('Todos los parámetros: ' . json_encode($request->all()));
        Log::info('IP Cliente: ' . $request->ip());
        Log::info('User Agent: ' . $request->userAgent());
        
        if (!$cuf) {
            Log::warning('❌ [datosFactura] CUF vacío o no proporcionado');
            return response()->json(['status' => 400, 'dateHour' => date('Y-m-d H:i:s'), 'title' => 'Parametro cuf requerido'], 400);
        }

        Log::info('🔍 [datosFactura] Consultando SIAT con CUF: ' . $cuf);
        
        // Primero intentar obtener desde SIAT
        try {
            $factura_siat = $this->getFacturaData($cuf);
            
            if ($factura_siat) {
                Log::info('✅ [datosFactura] Factura encontrada en SIAT');
                Log::info('📤 Respuesta SIAT: ' . json_encode($factura_siat, JSON_UNESCAPED_UNICODE));
                
                // Devolver en formato esperado por integración
                $response = ['ESTADO' => 'OK', 'ENTITY' => $factura_siat, 'MENSAJE' => ''];
                Log::info('📤 [datosFactura] Respuesta final enviada: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
                Log::info('═══════════════════════════════════════════════════════');
                return response()->json($response);
            }
            
            Log::warning('⚠️ [datosFactura] Factura NO encontrada en SIAT, buscando en BD local');
        } catch (\Exception $e) {
            Log::error('❌ [datosFactura] Error al consultar SIAT: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
        }

        // Fallback: buscar en la BD local
        Log::info('🔍 [datosFactura] Buscando en BD local con CUF: ' . $cuf);
        $customer_sale = \App\CustomerSale::where('cuf', $cuf)->first();
        
        if (!$customer_sale) {
            Log::warning('❌ [datosFactura] Factura NO encontrada en BD local');
            Log::info('═══════════════════════════════════════════════════════');
            return response()->json(['status' => 400, 'dateHour' => date('Y-m-d H:i:s'), 'title' => 'Factura no existe!'], 400);
        }

        Log::info('✅ [datosFactura] Factura encontrada en BD local');
        Log::info('CustomerSale ID: ' . $customer_sale->id);
        Log::info('Sale ID: ' . $customer_sale->sale_id);
        
        $sale = $customer_sale->sale;

        $entity = [
            'codigo_recepcion' => $customer_sale->codigo_recepcion ?? null,
            'nro_factura' => $customer_sale->nro_factura ?? null,
            'fecha_factura' => $sale ? date('Y-m-d H:i:s', strtotime($sale->date_sell)) : null,
            'idfactura' => $sale ? $sale->id : null,
            'cufd' => $customer_sale->codigo_cufd ?? null,
            'cuf' => $customer_sale->cuf ?? $cuf,
            'xml' => $customer_sale->xml ?? null,
        ];

        $response = ['ESTADO' => 'OK', 'ENTITY' => $entity, 'MENSAJE' => ''];
        Log::info('📤 [datosFactura] Respuesta de BD local: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
        Log::info('═══════════════════════════════════════════════════════');
        
        return response()->json($response);
    }


    public function reporteCobranza(Request $request)
    {
        $dataFilter = $request->all();
        $result = $this->reporteFacturaCobrada($dataFilter);
        if ($result['status'])
            return array('ESTADO' => $result['pdf']['ESTADO'], 'bytes' => $result['pdf']['bytes']);
        else
            return array('estado' => false, 'mensaje' => $result['mensaje']);
    }

    public function reporteRevertidos(Request $request)
    {
        $dataFilter = $request->all();
        $result = $this->reporteFacturaRevertida($dataFilter);
        if ($result['status'])
            return array('ESTADO' => $result['pdf']['ESTADO'], 'bytes' => $result['pdf']['bytes']);
        else
            return array('estado' => false, 'mensaje' => $result['mensaje']);
    }

    public function reporteArqueoC(Request $request)
    {
        $dataFilter = $request->all();
        $result = $this->reporteArqueoGeneral($dataFilter);
        if ($result)
            return array('ESTADO' => $result['pdf']['ESTADO'], 'bytes' => $result['pdf']['bytes']);
        else
            return array('estado' => false, 'mensaje' => $result['mensaje']);
    }

    public function reporteArqueoCateg(Request $request)
    {
        $dataFilter = $request->all();
        $result = $this->reporteArqueoCategoria($dataFilter);
        if ($result)
            return array('ESTADO' => $result['pdf']['ESTADO'], 'bytes' => $result['pdf']['bytes']);
        else
            return array('estado' => false, 'mensaje' => $result['mensaje']);
    }

    public function reporteLVPDF(Request $request)
    {
        $dataFilter = $request->all();
        $result = $this->reporteFacturasPDF($dataFilter);
        if ($result['status'] == true)
            return array('ESTADO' => $result['pdf']['ESTADO'], 'bytes' => $result['pdf']['bytes']);
        else
            return array('estado' => false, 'mensaje' => $result['mensaje']);
    }

    public function reporteLVEXCEL(Request $request)
    {
        $dataFilter = $request->all();
        $fileResponse = $this->reporteFacturasExcel($dataFilter);
        if ($fileResponse['status'] == true) {
            $filename = explode('=', $fileResponse['name']);
            return response()->download($fileResponse['file'], $filename[1]);
        } else
            return redirect()->back();
    }

    function obtenerParteDecimalLiteral($numero)
    {
        $parteEntera = floor($numero);
        $centavos = round(($numero - $parteEntera) * 100);
        return sprintf("%02d", $centavos) . '/100';
    }

    function costoActualizadoProducto($id_producto, $id_variant = null)
    {
        $costo = 0;
        if ($id_variant)
            $item = ProductPurchase::select('id', 'purchase_id', 'net_unit_cost')->where([['status', true], ['product_id', $id_producto], ['variant_id', $id_variant]])->orderBy('id', 'desc')->first();
        else
            $item = ProductPurchase::select('id', 'purchase_id', 'net_unit_cost')->where([['status', true], ['product_id', $id_producto]])->orderBy('id', 'desc')->first();
        if ($item) {
            //Log::info("Purchase get Cost id:" . $item->purchase_id);
            $costo = $item->net_unit_cost;
        } else {
            $producto = Product::select('id', 'cost')->find($id_producto);
            //Log::info("Product get Cost id:" . $producto->id);
            $costo = $producto->cost;
        }
        return $costo;
    }

    /**
     * Enviar factura por WhatsApp
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendInvoiceWhatsApp(Request $request)
    {
        try {
            Log::info('📥 Recibida petición sendInvoiceWhatsApp', [
                'request_all' => $request->all(),
                'sale_id' => $request->input('sale_id'),
                'phone' => $request->input('phone'),
            ]);

            $validator = Validator::make($request->all(), [
                'sale_id' => 'required|exists:sales,id',
                'phone' => 'required|string',
            ]);

            if ($validator->fails()) {
                Log::warning('❌ Validación fallida', [
                    'errors' => $validator->errors()->toArray()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Datos inválidos.',
                    'errors' => $validator->errors(),
                ], 400);
            }

            $sale_id = $request->input('sale_id');
            $phone = $request->input('phone');

            // Verificar que exista la venta
            $sale = Sale::find($sale_id);
            if (!$sale) {
                Log::warning('❌ Venta no encontrada', ['sale_id' => $sale_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Venta no encontrada.',
                ], 404);
            }

            // Verificar que la venta esté facturada
            $customer_sale = CustomerSale::where('sale_id', $sale_id)->first();
            if (!$customer_sale) {
                Log::warning('❌ Venta no facturada', ['sale_id' => $sale_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'La venta no está facturada. No se puede enviar por WhatsApp.',
                ], 400);
            }

            // Obtener datos de configuración general
            $general_setting = \App\GeneralSetting::current();
            $company_name = $general_setting ? $general_setting->site_title : 'GISUL';
            
            // Obtener NIT de la empresa desde pos_setting
            $pos_setting = \App\PosSetting::first();
            $nit_empresa = $pos_setting && isset($pos_setting->nit_representante) ? $pos_setting->nit_representante : '388615026';

            // Construir el mensaje personalizado
            $fecha_emision = $sale->created_at ? $sale->created_at->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
            
            $mensaje = "Estimado Cliente, *" . ($customer_sale->razon_social ?? 'Cliente') . "*\n\n";
            $mensaje .= "Le enviamos como Adjunto la factura en formato PDF del documento Fiscal correspondiente.\n\n";
            $mensaje .= "📄 *Nro. de Factura:* " . $customer_sale->nro_factura . "\n";
            $mensaje .= "📅 *Fecha de Emisión:* " . $fecha_emision . "\n";
            $mensaje .= "💰 *Total:* Bs. " . number_format($sale->grand_total, 2) . "\n\n";
            
            // Agregar enlace de consulta SIN si existe CUF
            if (!empty($customer_sale->cuf)) {
                $url_consulta_sin = "https://siat.impuestos.gob.bo/consulta/QR?nit=" . $nit_empresa . 
                                   "&cuf=" . $customer_sale->cuf . 
                                   "&numero=" . $customer_sale->nro_factura . 
                                   "&t=2";
                $mensaje .= "🔍 Puede consultar el estado de su factura directamente en el SIN:\n";
                $mensaje .= $url_consulta_sin . "\n\n";
            }
            
            $mensaje .= "¡Gracias por su preferencia! 🙏\n";
            $mensaje .= "Atentamente, *" . $company_name . "*";

            // Obtener los bytes del PDF
            $data = $this->getImprimirFactura($sale_id);
            
            if (!isset($data['bytes']) || empty($data['bytes'])) {
                Log::error('❌ No se pudo obtener bytes del PDF', ['sale_id' => $sale_id]);
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo generar el PDF de la factura',
                ], 500);
            }

            // Decodificar el base64 y guardar temporalmente
            $pdfContent = base64_decode($data['bytes']);
            $tempFileName = 'factura_' . $customer_sale->nro_factura . '_' . time() . '.pdf';
            $tempFilePath = storage_path('app/temp/' . $tempFileName);
            
            // Crear directorio temp si no existe
            if (!file_exists(storage_path('app/temp'))) {
                mkdir(storage_path('app/temp'), 0755, true);
            }
            
            // Guardar el PDF temporalmente
            file_put_contents($tempFilePath, $pdfContent);
            
            Log::info('📄 PDF guardado temporalmente', [
                'temp_path' => $tempFilePath,
                'phone' => $phone,
                'nro_factura' => $customer_sale->nro_factura,
                'file_size' => filesize($tempFilePath)
            ]);

            // Convertir el XML a TXT legible y guardarlo temporalmente
            $txtContent = null;
            $tempTxtPath = null;
            if (!empty($customer_sale->xml)) {
                try {
                    $txtContent = \App\Helpers\XmlToTextHelper::convertirFacturaSiatATexto($customer_sale->xml);
                    $tempTxtFileName = 'factura_' . $customer_sale->nro_factura . '_detalle_' . time() . '.txt';
                    $tempTxtPath = storage_path('app/temp/' . $tempTxtFileName);
                    file_put_contents($tempTxtPath, $txtContent);
                    
                    Log::info('📝 TXT de factura generado', [
                        'temp_txt_path' => $tempTxtPath,
                        'nro_factura' => $customer_sale->nro_factura,
                        'txt_size' => filesize($tempTxtPath)
                    ]);
                } catch (\Exception $e) {
                    Log::warning('⚠️ No se pudo generar TXT del XML', [
                        'error' => $e->getMessage(),
                        'sale_id' => $sale_id
                    ]);
                }
            }

            // Usar el helper para enviar el documento por upload (primero el PDF)
            $helper_result = \App\Helpers\WhatsAppHelper::sendDocumentUpload(
                $phone,
                $tempFilePath,
                'Factura-' . $customer_sale->nro_factura . '.pdf',
                $mensaje
            );

            // Si el PDF se envió correctamente y existe el TXT, enviar también el TXT
            if ($helper_result['success'] && $tempTxtPath && file_exists($tempTxtPath)) {
                try {
                    $mensaje_txt = "📋 *Detalle de la Factura en texto plano*\n\n";
                    $mensaje_txt .= "Este archivo contiene la información detallada de su factura en formato texto para su referencia.";
                    
                    $helper_result_txt = \App\Helpers\WhatsAppHelper::sendDocumentUpload(
                        $phone,
                        $tempTxtPath,
                        'Factura-' . $customer_sale->nro_factura . '-Detalle.txt',
                        $mensaje_txt
                    );
                    
                    if ($helper_result_txt['success']) {
                        Log::info('✅ Archivo TXT enviado exitosamente', [
                            'sale_id' => $sale_id,
                            'phone' => $phone,
                            'txt_file' => $tempTxtPath
                        ]);
                    } else {
                        Log::warning('⚠️ Error al enviar archivo TXT (PDF ya enviado)', [
                            'error' => $helper_result_txt['error'] ?? 'Error desconocido'
                        ]);
                    }
                    
                    // Eliminar el archivo TXT temporal
                    if (file_exists($tempTxtPath)) {
                        unlink($tempTxtPath);
                        Log::info('🗑️ Archivo TXT temporal eliminado', ['temp_path' => $tempTxtPath]);
                    }
                } catch (\Exception $e) {
                    Log::warning('⚠️ Excepción al enviar TXT', [
                        'error' => $e->getMessage(),
                        'sale_id' => $sale_id
                    ]);
                }
            }

            // Eliminar el archivo PDF temporal después de enviar
            if (file_exists($tempFilePath)) {
                unlink($tempFilePath);
                Log::info('🗑️ Archivo temporal eliminado', ['temp_path' => $tempFilePath]);
            }

            if ($helper_result['success']) {
                Log::info('✅ Factura enviada por WhatsApp exitosamente', [
                    'sale_id' => $sale_id,
                    'phone' => $phone,
                    'reference_no' => $sale->reference_no,
                    'pdf_sent' => true,
                    'txt_sent' => ($tempTxtPath && file_exists($tempTxtPath)),
                    'whatsapp_response' => $helper_result
                ]);

                $mensaje_respuesta = '✅ Factura PDF enviada exitosamente por WhatsApp';
                if ($tempTxtPath) {
                    $mensaje_respuesta .= ' junto con el detalle en formato texto';
                }

                return response()->json([
                    'success' => true,
                    'message' => $mensaje_respuesta,
                ]);
            } else {
                Log::error('❌ Error al enviar factura por WhatsApp', [
                    'sale_id' => $sale_id,
                    'phone' => $phone,
                    'error' => $helper_result['error'] ?? 'Error desconocido',
                    'full_response' => $helper_result
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Error al enviar factura: ' . ($helper_result['error'] ?? 'Error desconocido'),
                ], 500);
            }
        } catch (\Throwable $e) {
            Log::error('💥 Excepción en sendInvoiceWhatsApp', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al procesar la solicitud: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Valida obligatoriamente un NIT contra SIAT (verifica.nit).
     * Solo se considera válido cuando SIAT devuelve código 986 (NIT ACTIVO).
     */
    protected function validarNitEnSiatObligatorio($nit)
    {
        $nitClean = trim((string) $nit);
        if ($nitClean === '' || !ctype_digit($nitClean)) {
            return [
                'valid' => false,
                'codigo' => null,
                'descripcion' => 'NIT vacío o formato inválido',
                'message' => 'Debe ingresar un número de NIT válido (solo dígitos) para emitir factura con tipo de documento NIT.',
            ];
        }

        try {
            if (empty(session('token_siat')) || !session('auth_siat', false)) {
                $this->getToken();
            }

            $response = $this->getResponseNIT($nitClean);
            if (is_array($response) && !empty($response['MENSAJES']) && is_array($response['MENSAJES'])) {
                $firstMsg = reset($response['MENSAJES']);
                $codigo = isset($firstMsg['codigo']) ? (int) $firstMsg['codigo'] : null;
                $descripcion = trim((string) ($firstMsg['descripcion'] ?? ''));

                if ($codigo === 986) {
                    return [
                        'valid' => true,
                        'codigo' => 986,
                        'descripcion' => $descripcion !== '' ? $descripcion : 'NIT ACTIVO',
                        'message' => 'NIT válido en SIAT.',
                    ];
                }

                $detalle = $descripcion !== '' ? $descripcion : ('Código SIAT ' . ($codigo ?? 'desconocido'));
                return [
                    'valid' => false,
                    'codigo' => $codigo,
                    'descripcion' => $detalle,
                    'message' => 'El NIT ' . $nitClean . ' no es válido en SIAT (' . $detalle . '). Avise al cliente para corregir el NIT o cambie el tipo de documento antes de facturar.',
                ];
            }

            return [
                'valid' => false,
                'codigo' => null,
                'descripcion' => 'Sin respuesta de SIAT',
                'message' => 'No se pudo validar el NIT ' . $nitClean . ' en SIAT (sin respuesta del servicio). Intente nuevamente antes de facturar.',
            ];
        } catch (\Throwable $e) {
            Log::error('Error validando NIT obligatorio en SIAT', [
                'nit' => $nitClean,
                'error' => $e->getMessage(),
            ]);
            return [
                'valid' => false,
                'codigo' => null,
                'descripcion' => $e->getMessage(),
                'message' => 'No se pudo validar el NIT ' . $nitClean . ' en SIAT. Intente nuevamente antes de facturar.',
            ];
        }
    }

    /**
     * Determina si el usuario autenticado tiene rol de Administrador.
     */
    protected function isAdminUser($user)
    {
        if (!$user) {
            return false;
        }
        if ((int) $user->role_id <= 2) {
            return true;
        }
        $role = $user->role_id ? Role::find($user->role_id) : null;
        if ($role && in_array(strtolower(trim((string) ($role->name ?? ''))), ['admin', 'superadmin', 'administrador', 'propietario', 'owner'], true)) {
            return true;
        }
        return false;
    }

    /**
     * Normaliza texto para comparación tolerante (espacios/mayúsculas).
     */
    protected function normalizarTextoComparacion($texto)
    {
        $texto = mb_strtolower(trim((string) $texto), 'UTF-8');
        return preg_replace('/\s+/', ' ', $texto);
    }

    /**
     * Extrae fecha YYYY-MM-DD desde fechaEmision devuelta por SIAT.
     */
    protected function extraerFechaIsoFactura($fechaRaw)
    {
        $fechaRaw = trim((string) $fechaRaw);
        if ($fechaRaw === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $fechaRaw, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $fechaRaw, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        $ts = strtotime($fechaRaw);
        return $ts ? date('Y-m-d', $ts) : null;
    }

    /**
     * Consulta y filtra facturas ACTIVAS del Libro de Ventas que coinciden en fecha, cliente, monto
     * y que NO están asociadas a ninguna otra Nota de Venta (NRV).
     */
    protected function buscarFacturasCandidatasReenlace(Sale $sale, $documentoSector = 1)
    {
        $saleDateRaw = $sale->date_sell ?: $sale->created_at;
        $saleDate = date('Y-m-d', strtotime((string) $saleDateRaw));
        $saleTotal = round((float) $sale->grand_total, 2);

        $customer = $sale->customer;
        $biller = $sale->biller;

        $sucursal = ($biller && $biller->sucursal !== null) ? (string) $biller->sucursal : '0';
        $puntoVenta = ($biller && $biller->punto_venta_siat !== null) ? (string) $biller->punto_venta_siat : '0';

        // Asegurar token SIAT
        if (empty(session('token_siat')) || !session('auth_siat', false)) {
            try {
                $this->getToken();
            } catch (\Throwable $e) {
                // Continuar; buscarFacturasxLibro reportará si falta token
            }
        }

        $dataFilter = [
            'numeroFactura' => 0,
            'documentoSector' => (string) $documentoSector,
            'fechaInc' => $saleDate,
            'fechaFin' => $saleDate,
            'opcion' => 'razonSocial',
            'puntoVenta' => $puntoVenta,
            'sucursal' => $sucursal,
            'estadoFactura' => 'A',
            'pagina' => 0,
            'fila' => 100,
            'valor' => '',
            'cuf' => '',
        ];

        $resultado = $this->buscarFacturasxLibro($dataFilter);
        if (empty($resultado['status'])) {
            return [
                'status' => false,
                'message' => $resultado['mensaje'] ?? 'No se pudo consultar el Libro de Ventas en SIAT.',
                'facturas' => [],
                'total_consultadas' => 0,
                'sale_date' => $saleDate,
                'sale_total' => $saleTotal,
            ];
        }

        $facturasLibro = is_array($resultado['facturas'] ?? null) ? $resultado['facturas'] : [];

        // CUFs ya enlazados a cualquier otra NRV con factura activa (no ANULADO)
        $cufsEnlazados = CustomerSale::whereNotNull('cuf')
            ->where('cuf', '!=', '')
            ->where('sale_id', '!=', $sale->id)
            ->where(function ($q) {
                $q->whereNull('estado_factura')
                    ->orWhere('estado_factura', '!=', 'ANULADO');
            })
            ->pluck('sale_id', 'cuf')
            ->toArray();

        // Datos del cliente de la venta para comparación estricta
        $customerDoc = preg_replace('/[^a-zA-Z0-9]/', '', trim((string) ($customer->valor_documento ?? '')));
        $customerNameNorm = $this->normalizarTextoComparacion($customer->name ?? '');
        $customerCodFijo = trim((string) ($customer->codigofijo ?? ''));
        $customerIdStr = $customer ? (string) $customer->id : '';

        $candidatas = [];
        foreach ($facturasLibro as $inv) {
            $estadoUpper = strtoupper(trim((string) ($inv['estado'] ?? '')));
            if ($estadoUpper !== 'A') {
                continue;
            }

            $cuf = trim((string) ($inv['cuf'] ?? ''));
            if ($cuf === '' || isset($cufsEnlazados[$cuf])) {
                continue;
            }

            // 1. Validar fecha exacta
            $invDate = $this->extraerFechaIsoFactura($inv['fechaEmision'] ?? '');
            if ($invDate !== $saleDate) {
                continue;
            }

            // 2. Validar monto exacto
            $invTotalRaw = str_replace(',', '', (string) ($inv['montoTotal'] ?? 0));
            $invTotal = round((float) $invTotalRaw, 2);
            if (abs($invTotal - $saleTotal) >= 0.01) {
                continue;
            }

            // 3. Validar cliente (NIT/CI, código cliente o razón social)
            $invDoc = preg_replace('/[^a-zA-Z0-9]/', '', trim((string) ($inv['numeroDocumento'] ?? '')));
            $invCodCliente = trim((string) ($inv['codigoCliente'] ?? ''));
            $invRazonRaw = trim((string) ($inv['nombreRazonSocial'] ?? ''));
            // Si viene con pipes tipo "ERLINDA RIBERA|1578|", tomar el nombre base
            if (strpos($invRazonRaw, '|') !== false) {
                $invRazonBase = explode('|', $invRazonRaw)[0];
            } else {
                $invRazonBase = $invRazonRaw;
            }
            $invRazonNorm = $this->normalizarTextoComparacion($invRazonBase);

            $matchDoc = ($customerDoc !== '' && $customerDoc !== '0' && $invDoc !== '' && strcasecmp($customerDoc, $invDoc) === 0);
            $matchCod = ($invCodCliente !== '' && (($customerCodFijo !== '' && $invCodCliente === $customerCodFijo) || ($customerIdStr !== '' && $invCodCliente === $customerIdStr)));
            $matchName = ($customerNameNorm !== '' && $invRazonNorm !== '' && $customerNameNorm === $invRazonNorm);

            if (!$matchDoc && !$matchCod && !$matchName) {
                continue;
            }

            $rawOnline = $inv['online'] ?? null;
            $codigoRecepcionRaw = trim((string) ($inv['codigo_recepcion'] ?? ''));
            $isOnline = ($rawOnline === null)
                ? (strtoupper($codigoRecepcionRaw) !== 'CONTINGENCIA')
                : filter_var($rawOnline, FILTER_VALIDATE_BOOLEAN);

            $candidatas[] = [
                'numeroFactura' => $inv['numeroFactura'] ?? null,
                'cuf' => $cuf,
                'fechaEmision' => $inv['fechaEmision'] ?? $saleDate,
                'fechaIso' => $invDate,
                'numeroDocumento' => $inv['numeroDocumento'] ?? '',
                'complemento' => $inv['complemento'] ?? null,
                'nombreRazonSocial' => $invRazonBase,
                'codigoCliente' => $invCodCliente,
                'montoTotal' => $invTotal,
                'codigoDocumentoSector' => (int) ($inv['codigoDocumentoSector'] ?? $documentoSector),
                'codigoSucursal' => (int) ($inv['codigoSucursal'] ?? $sucursal),
                'codigoPuntoVenta' => (int) ($inv['codigoPuntoVenta'] ?? $puntoVenta),
                'codigo_recepcion' => $codigoRecepcionRaw,
                'online' => $isOnline,
                'estado' => $isOnline ? 'VIGENTE' : 'CONTINGENCIA',
            ];
        }

        return [
            'status' => true,
            'facturas' => $candidatas,
            'total_consultadas' => count($facturasLibro),
            'sale_date' => $saleDate,
            'sale_total' => $saleTotal,
        ];
    }

    /**
     * [ADMIN] Lista facturas activas del Libro de Ventas elegibles para reenlazar a una Nota de Venta.
     */
    public function getFacturasDisponiblesReenlace(Request $request, $id)
    {
        if (!$this->isAdminUser(Auth::user())) {
            return response()->json([
                'status' => false,
                'message' => 'Acceso denegado. Esta opción es exclusiva para Administradores.',
            ], 403);
        }

        $sale = Sale::with(['customer', 'biller', 'customerSale'])->find($id);
        if (!$sale) {
            return response()->json(['status' => false, 'message' => 'Nota de venta no encontrada.'], 404);
        }

        // Validar que la NRV no tenga ya una factura vigente
        $ventaFacturada = $sale->customerSale;
        if ($ventaFacturada) {
            $estadoActual = strtoupper(trim((string) ($ventaFacturada->estado_factura ?? '')));
            if (!in_array($estadoActual, ['', 'ANULADO', 'RECHAZADA', 'RECHAZADA NO VALIDA', 'ERROR'], true) && (!empty($ventaFacturada->cuf) || !empty($ventaFacturada->nro_factura))) {
                return response()->json([
                    'status' => false,
                    'message' => 'Esta venta ya tiene una factura activa enlazada (#' . ($ventaFacturada->nro_factura ?? 'N/A') . ').',
                ], 422);
            }
        }

        $documentoSector = (int) $request->query('documentoSector', 1);
        if (!in_array($documentoSector, [1, 2, 13], true)) {
            $documentoSector = 1;
        }

        $res = $this->buscarFacturasCandidatasReenlace($sale, $documentoSector);
        if (!$res['status']) {
            return response()->json($res, 502);
        }

        return response()->json([
            'status' => true,
            'sale' => [
                'id' => $sale->id,
                'reference_no' => $sale->reference_no,
                'date' => $res['sale_date'],
                'grand_total' => $res['sale_total'],
                'customer_name' => optional($sale->customer)->name ?? 'Sin cliente',
                'customer_doc' => optional($sale->customer)->valor_documento ?? '',
                'biller_name' => optional($sale->biller)->name ?? 'N/A',
            ],
            'facturas' => $res['facturas'],
            'total_consultadas' => $res['total_consultadas'],
        ]);
    }

    /**
     * [ADMIN] Reenlaza una factura activa y disponible (del Libro de Ventas) a una Nota de Venta sin factura.
     */
    public function reenlazarFactura(Request $request, $id)
    {
        if (!$this->isAdminUser(Auth::user())) {
            return response()->json([
                'status' => false,
                'message' => 'Acceso denegado. Esta opción es exclusiva para Administradores.',
            ], 403);
        }

        $cuf = trim((string) $request->input('cuf', ''));
        $documentoSector = (int) $request->input('documentoSector', 1);
        if ($cuf === '') {
            return response()->json(['status' => false, 'message' => 'Debe seleccionar una factura (CUF requerido).'], 422);
        }

        $sale = Sale::with(['customer', 'biller', 'customerSale'])->find($id);
        if (!$sale) {
            return response()->json(['status' => false, 'message' => 'Nota de venta no encontrada.'], 404);
        }

        // Re-validar que la NRV no tenga ya una factura vigente
        $ventaFacturada = $sale->customerSale;
        if ($ventaFacturada) {
            $estadoActual = strtoupper(trim((string) ($ventaFacturada->estado_factura ?? '')));
            if (!in_array($estadoActual, ['', 'ANULADO', 'RECHAZADA', 'RECHAZADA NO VALIDA', 'ERROR'], true) && (!empty($ventaFacturada->cuf) || !empty($ventaFacturada->nro_factura))) {
                return response()->json([
                    'status' => false,
                    'message' => 'Esta venta ya tiene una factura activa enlazada (#' . ($ventaFacturada->nro_factura ?? 'N/A') . ').',
                ], 422);
            }
        }

        // Re-validar contra el servidor SIAT todas las condiciones (fecha, cliente, monto, estado activo, no enlazada a otra NRV)
        $res = $this->buscarFacturasCandidatasReenlace($sale, $documentoSector);
        if (!$res['status']) {
            return response()->json(['status' => false, 'message' => $res['message']], 502);
        }

        $facturaElegida = null;
        foreach ($res['facturas'] as $cand) {
            if ($cand['cuf'] === $cuf) {
                $facturaElegida = $cand;
                break;
            }
        }

        if (!$facturaElegida) {
            return response()->json([
                'status' => false,
                'message' => 'La factura seleccionada no cumple con todas las validaciones (fecha, cliente, monto, estado activo y sin asociación a otra NRV).',
            ], 422);
        }

        // Verificación final de concurrencia: asegurar que el CUF no haya sido asociado a otra NRV
        $yaAsociada = CustomerSale::where('cuf', $cuf)
            ->where('sale_id', '!=', $sale->id)
            ->where(function ($q) {
                $q->whereNull('estado_factura')
                    ->orWhere('estado_factura', '!=', 'ANULADO');
            })
            ->first();

        if ($yaAsociada) {
            return response()->json([
                'status' => false,
                'message' => 'Esta factura ya se encuentra asociada a otra Nota de Venta (sale_id #' . $yaAsociada->sale_id . ').',
            ], 409);
        }

        try {
            \DB::transaction(function () use ($sale, $facturaElegida) {
                $customer = $sale->customer;
                $user = Auth::user();

                $datosEnlace = [
                    'sale_id' => $sale->id,
                    'customer_id' => $sale->customer_id,
                    'codigofijo' => $facturaElegida['codigoCliente'] !== '' ? $facturaElegida['codigoCliente'] : (optional($customer)->codigofijo ?? $sale->customer_id),
                    'razon_social' => $facturaElegida['nombreRazonSocial'] !== '' ? $facturaElegida['nombreRazonSocial'] : (optional($customer)->name ?? ''),
                    'email' => optional($customer)->email ?? '',
                    'tipo_documento' => optional($customer)->tipo_documento ?? 1,
                    'valor_documento' => $facturaElegida['numeroDocumento'] !== '' ? $facturaElegida['numeroDocumento'] : (optional($customer)->valor_documento ?? '0'),
                    'complemento_documento' => $facturaElegida['complemento'] ?? optional($customer)->complemento_documento,
                    'nro_factura' => $facturaElegida['numeroFactura'],
                    'codigo_recepcion' => $facturaElegida['codigo_recepcion'] ?? '',
                    'cuf' => $facturaElegida['cuf'],
                    'estado_factura' => $facturaElegida['estado'],
                    'sucursal' => $facturaElegida['codigoSucursal'],
                    'codigo_punto_venta' => $facturaElegida['codigoPuntoVenta'],
                    'codigo_documento_sector' => $facturaElegida['codigoDocumentoSector'],
                    'usuario' => $user ? $user->name : 'admin',
                ];

                $existente = CustomerSale::where('sale_id', $sale->id)->first();
                if ($existente) {
                    $existente->update($datosEnlace);
                } else {
                    CustomerSale::create($datosEnlace);
                }
            });

            Log::info('ADMIN REENLACE FACTURA: Factura re-enlazada exitosamente a Nota de Venta', [
                'admin_user_id' => optional(Auth::user())->id,
                'admin_user_name' => optional(Auth::user())->name,
                'sale_id' => $sale->id,
                'reference_no' => $sale->reference_no,
                'nro_factura' => $facturaElegida['numeroFactura'],
                'cuf' => $facturaElegida['cuf'],
                'monto' => $facturaElegida['montoTotal'],
                'fecha' => $facturaElegida['fechaEmision'],
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Factura #' . $facturaElegida['numeroFactura'] . ' re-enlazada exitosamente a ' . $sale->reference_no . '.',
            ]);
        } catch (\Throwable $e) {
            Log::error('ADMIN REENLACE FACTURA: Error al guardar enlace', [
                'sale_id' => $sale->id,
                'cuf' => $cuf,
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'status' => false,
                'message' => 'Error al reenlazar la factura: ' . $e->getMessage(),
            ], 500);
        }
    }
}
