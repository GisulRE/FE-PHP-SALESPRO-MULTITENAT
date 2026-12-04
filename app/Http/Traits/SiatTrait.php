<?php

namespace App\Http\Traits;

use App\Biller;
use App\ControlContingencia;
use App\ControlContingenciaPaquetes;
use App\CredencialCafc;
use App\CustomerSale;
use App\FacturaMasiva;
use App\FacturaMasivaPaquetes;
use App\Payment;
use App\PosSetting;
use App\Product;
use App\Sale;
// PhpSpreadsheet para adjuntar archivos CSV
use App\SiatActividadEconomica;
use App\SiatCufd;
use App\SiatDocumentoSector;
use App\SiatLeyendaFactura;
use App\SiatParametricaVario;
use App\SiatProductoServicio;
use App\SiatPuntoVenta;
use App\SiatSucursal;
use App\Tax;
use App\Unit;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Log;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;

trait SiatTrait
{

    public function pickRandomLeyenda($leyendas)
    {
        if ($leyendas instanceof \Illuminate\Support\Collection && $leyendas->isNotEmpty()) {
            return $leyendas->random();
        }

        return new SiatLeyendaFactura(['descripcion_leyenda' => 'Gracias por su preferencia.']);
    }

    private function writeSiatDebug(string $event, array $context = []): void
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
            // No romper el flujo funcional por un fallo de logging.
        }
    }

    public function getToken()
    {
        $company_id = Session::get('login_company_id') ?? (auth()->check() ? auth()->user()->company_id : null);
        
        if ($company_id && \Illuminate\Support\Facades\Cache::has('siat_token_' . $company_id)) {
            $cachedToken = \Illuminate\Support\Facades\Cache::get('siat_token_' . $company_id);
            Session::put('auth_siat', true);
            Session::put('token_siat', $cachedToken);
            return;
        }

        $pos_setting = $company_id 
            ? PosSetting::where('company_id', $company_id)->first() 
            : null;
        if (!$pos_setting) {
            $pos_setting = PosSetting::latest()->first();
        }

        $user_siat = optional($pos_setting)->user_siat ?? '';
        $pass_siat = optional($pos_setting)->pass_siat ?? '';
        $url_siat = optional($pos_setting)->url_siat ?? '';

        if (!$user_siat || !$pass_siat || !$url_siat) {
            Session::put('auth_siat', false);
            return;
        }

        $url_token = $url_siat . '/TokenRest/v1/token';

        try {
            $response = Http::timeout(2)->post($url_token, [
                'dataPassword' => $pass_siat,
                'dataUser' => $user_siat,
            ]);
        } catch (\Throwable $th) {
            Session::put('auth_siat', false);
            return;
        }

        $http_status = $response->status();

        Session::put('auth_siat', true);
        if ($response->successful()) {
            $token_siat = $response->json();
            if (empty($token_siat['token'])) {
                Session::put('auth_siat', false);
                return;
            }
            Session::put('token_siat', $token_siat['token']);
            if ($company_id) {
                \Illuminate\Support\Facades\Cache::put('siat_token_' . $company_id, $token_siat['token'], now()->addMinutes(60));
            }
            return;
        }
        //error >500
        if ($response->serverError()) {
            Log::warning('[getToken] Error 5xx del servidor SIAT al obtener token', [
                'http_status' => $http_status,
                'body'        => $response->body(),
            ]);
            Session::put('auth_siat', false);
            return;
        }
        //error 403 — cuenta suspendida por falta de pago
        if ($http_status === 403) {
            $body = $response->json();
            $errorMsg = $body['error'] ?? 'El acceso al sistema SIAT ha sido suspendido. Regularice su situación.';
            Log::error('[getToken] Acceso SIAT suspendido (403)', [
                'url'   => $url_token,
                'error' => $errorMsg,
            ]);
            Session::put('auth_siat', false);
            Session::put('siat_account_suspended', $errorMsg);
            return;
        }
        //error >400
        if ($response->clientError()) {
            Log::warning('[getToken] Error 4xx — credenciales SIAT inválidas o endpoint incorrecto', [
                'http_status' => $http_status,
                'url'         => $url_token,
                'user_siat'   => $user_siat,
                'body'        => $response->body(),
            ]);
            Session::put('auth_siat', false);
            return;
        }

        Log::warning('[getToken] Respuesta inesperada del servidor de token', [
            'http_status' => $http_status,
            'body'        => $response->body(),
        ]);
        Session::put('auth_siat', false);
        return;
    }

    //retorna el response
    public function getResponse($nit, $sucursal_id, $p_venta)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/sincronizacion/v1/registrossincronizar/nit';
        $query = '?nit=' . $nit . '&puntoVenta=' . $p_venta . '&sucursal=' . $sucursal_id;
        $url = $host . $path . $query;

        Log::info("SINCRONIZACION SIAT");
        Log::info("URL => " . $url);

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->get($url);
            
            $http_status = $response->status();
            
            //entre 200 y 299
            if ($response->successful()) {
                $status = $response->json();
                Log::info("SIAT SYNC RESPONSE", [
                    'status' => $http_status,
                    'response' => $status,
                ]);
                return $status;
            }
            //error >500
            if ($response->serverError()) {
                Log::error("SIAT SYNC ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_SERVIDOR_5xx',
                    'response' => $response->body(),
                ]);
                $msj = 'Problemas de conexión Siat';
                Session::flash('warning', $msj);
                return;
            }
            //error >400
            if ($response->clientError()) {
                Log::error("SIAT SYNC ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_CLIENTE_4xx',
                    'response' => $response->body(),
                ]);
                $msj = 'Error | Credenciales inválidas';
                Session::flash('warning', $msj);
                return;
            }
        } catch (Exception $e) {
            Log::error("SIAT SYNC EXCEPTION", [
                'error' => $e->getMessage(),
            ]);
            Session::flash('warning', $e->getMessage());
            return;
        }
    }

    //Envia un registro individual de sincronización via POST
    public function postSincronizar($data)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $url = $host . '/sincronizacion/v1';

        Log::info("SIAT POST SINCRONIZAR REQUEST", [
            'url' => $url,
            'method' => 'POST',
            'body' => $data,
        ]);

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
                'Content-Type' => 'application/json',
            ])->post($url, $data);

            $http_status = $response->status();

            if ($response->successful()) {
                $status = $response->json();
                Log::info("SIAT POST SINCRONIZAR RESPONSE", [
                    'status' => $http_status,
                    'response' => $status,
                ]);
                return $status;
            }

            if ($response->serverError()) {
                Log::error("SIAT POST SINCRONIZAR ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_SERVIDOR_5xx',
                    'response' => $response->body(),
                ]);
                Session::flash('warning', 'Problemas de conexión Siat');
                return;
            }

            if ($response->clientError()) {
                Log::error("SIAT POST SINCRONIZAR ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_CLIENTE_4xx',
                    'response' => $response->body(),
                ]);
                Session::flash('warning', 'Error | Credenciales inválidas');
                return;
            }
        } catch (Exception $e) {
            Log::error("SIAT POST SINCRONIZAR EXCEPTION", [
                'error' => $e->getMessage(),
            ]);
            Session::flash('warning', $e->getMessage());
            return;
        }
    }

    //Obtiene lista de datos sincronizados desde /datosincronizado/v1/listar-nit via POST
    public function postListarNit($body)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $url = $host . '/datosincronizado/v1/listar-nit';

        Log::info("SIAT POST LISTAR NIT REQUEST", [
            'url' => $url,
            'method' => 'POST',
            'body' => $body,
        ]);

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
                'Content-Type' => 'application/json',
            ])->post($url, $body);

            $http_status = $response->status();

            if ($response->successful()) {
                $data = $response->json();
                Log::info("SIAT POST LISTAR NIT RESPONSE", [
                    'status' => $http_status,
                    'total_entities' => isset($data['ENTITIES']) ? count($data['ENTITIES']) : 0,
                ]);
                return $data;
            }

            if ($response->serverError()) {
                Log::error("SIAT POST LISTAR NIT ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_SERVIDOR_5xx',
                    'response' => $response->body(),
                ]);
                Session::flash('warning', 'Problemas de conexión Siat');
                return;
            }

            if ($response->clientError()) {
                Log::error("SIAT POST LISTAR NIT ERROR", [
                    'status' => $http_status,
                    'type' => 'ERROR_DEL_CLIENTE_4xx',
                    'response' => $response->body(),
                ]);
                Session::flash('warning', 'Error | Credenciales inválidas');
                return;
            }
        } catch (Exception $e) {
            Log::error("SIAT POST LISTAR NIT EXCEPTION", [
                'error' => $e->getMessage(),
            ]);
            Session::flash('warning', $e->getMessage());
            return;
        }
    }

    //Obtiene el catálogo de Eventos Significativos (motivos de Modo Contingencia) directamente del SIAT,
    //usando el mismo endpoint /datosincronizado/v1/listar-nit que "Datos Sincronizados" del Panel SIAT.
    public function obtenerEventosSignificativosDesdeSiat()
    {
        $pos_setting = PosSetting::latest()->first();
        if (!$pos_setting || !$pos_setting->nit_emisor) {
            return null;
        }

        if (!Session::get('token_siat')) {
            $this->getToken();
        }
        if (!Session::get('token_siat')) {
            return null;
        }

        $body = [
            'nit' => $pos_setting->nit_emisor,
            'parametro' => 'evento_significativos',
            'sucursal' => 0,
            'codigoPuntoVenta' => 0,
        ];

        $response = $this->postListarNit($body);
        if (!$response || !isset($response['ENTITIES']) || !is_array($response['ENTITIES'])) {
            return null;
        }

        $eventos = collect($response['ENTITIES'])
            ->unique('valor')
            ->sortBy(function ($item) {
                return (int) $item['valor'];
            })
            ->map(function ($item) {
                return (object) [
                    'codigo_clasificador' => $item['valor'],
                    'descripcion' => $item['descripcion'],
                ];
            })
            ->values();

        return $eventos->isEmpty() ? null : $eventos;
    }

    //Consulta la operación, y busca la tabla determinada
    public function llenarTablaxOperacion($operacion, $response, $sucursal, $p_venta)
    {
        try {
            $textOpe = $this->textOperacion($operacion);
            if ($textOpe == null) {
                return redirect()->route('siat_panel.log_siat')->with('warning', 'Operación no encontrada');
            }

            if ($textOpe === "ACTIVIDADES") {
                $this->setActividadEconomica($textOpe, $response, $sucursal, $p_venta);
                return;
            }
            if ($textOpe === "ACTIVIDADES_DOCUMENTO_SECTOR") {
                $this->setDocumentoSector($textOpe, $response, $sucursal, $p_venta);
                return;
            }
            if ($textOpe === "PRODUCTOS") {
                $this->setProductosServicios($textOpe, $response, $sucursal, $p_venta);
                return;
            }
            if ($textOpe === "LEYENDAS_FACTURA") {
                $this->setLeyendasFactura($textOpe, $response, $sucursal, $p_venta);
                return;
            }
            if ($textOpe) {
                $this->setParametricaVarios($operacion, $response, $sucursal, $p_venta);
                return;
            }
        } catch (\Excepcion $e) {
            return redirect()->route('siat_panel.log_siat')->with('warning', 'Operación no encontrada');
        }
    }
    //insertar todo lo relacionado a Actividad Económica
    public function setActividadEconomica($textOpe, $response, $sucursal, $p_venta)
    {
        try {
            //Obtener solo los datos de la operacion "ACTIVIDADES"
            $items = $response[$textOpe] ?? [];
            if (empty($items)) {
                return;
            }
            $user = Auth::check() ? Auth::user()->id : null;
            $company_id = Auth::check() ? Auth::user()->company_id : (Session::get('company_id') ?? null);
            $id_empresa = Session::get('siat_id_empresa') ?? (PosSetting::where('company_id', $company_id)->first()->id_empresa_siat ?? null);

            //Consultar si hay tuplas de la empresa con Sucursal-PuntoVenta, y eliminarlas antes de insertar
            $query = SiatActividadEconomica::where('sucursal', $sucursal)->where('codigo_punto_venta', $p_venta);
            if ($company_id) {
                $query->where('company_id', $company_id);
            }
            $query->delete();

            //Insertar los datos en lote
            $now = now();
            $batch = [];
            foreach ($items as $item) {
                $batch[] = [
                    'company_id' => $company_id,
                    'id_empresa' => $id_empresa,
                    'codigo_caeb' => $item['codigoCaeb'] ?? ($item['clave'] ?? ''),
                    'descripcion' => $item['descripcion'] ?? '',
                    'tipo_actividad' => $item['tipoActividad'] ?? ($item['valor'] ?? ''),
                    'usuario_alta' => $user,
                    'sucursal' => $sucursal,
                    'codigo_punto_venta' => $p_venta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 100) {
                    \Illuminate\Support\Facades\DB::table('siat_actividades_economicas')->insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                \Illuminate\Support\Facades\DB::table('siat_actividades_economicas')->insert($batch);
            }
        } catch (\Throwable $e) {
            Log::error("SIAT setActividadEconomica ERROR: " . $e->getMessage());
        }
    }

    //insertar todo lo relacionado a Documento Sector
    public function setDocumentoSector($textOpe, $response, $sucursal, $p_venta)
    {
        try {
            //Obtener solo los datos de la operacion "ACTIVIDADES_DOCUMENTO_SECTOR"
            $items = $response[$textOpe] ?? [];
            if (empty($items)) {
                return;
            }
            $user = Auth::check() ? Auth::user()->id : null;
            $company_id = Auth::check() ? Auth::user()->company_id : (Session::get('company_id') ?? null);
            $id_empresa = Session::get('siat_id_empresa') ?? (PosSetting::where('company_id', $company_id)->first()->id_empresa_siat ?? null);

            //Consultar si hay tuplas de la empresa con Sucursal-PuntoVenta, y eliminarlas antes de insertar
            $query = SiatDocumentoSector::where('sucursal', $sucursal)->where('codigo_punto_venta', $p_venta);
            if ($company_id) {
                $query->where('company_id', $company_id);
            }
            $query->delete();

            //Insertar los datos en lote
            $now = now();
            $batch = [];
            foreach ($items as $item) {
                $batch[] = [
                    'company_id' => $company_id,
                    'id_empresa' => $id_empresa,
                    'codigo_actividad' => $item['codigoActividad'] ?? ($item['clave'] ?? ''),
                    'codigo_documento_sector' => $item['codigoDocumentoSector'] ?? ($item['valor'] ?? ''),
                    'tipo_documento_sector' => $item['tipoDocumentoSector'] ?? ($item['descripcion'] ?? ''),
                    'usuario_alta' => $user,
                    'sucursal' => $sucursal,
                    'codigo_punto_venta' => $p_venta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 100) {
                    \Illuminate\Support\Facades\DB::table('siat_documento_sector')->insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                \Illuminate\Support\Facades\DB::table('siat_documento_sector')->insert($batch);
            }
        } catch (\Throwable $e) {
            Log::error("SIAT setDocumentoSector ERROR: " . $e->getMessage());
        }
    }

    //insertar todo lo relacionado a Productos/Servicios
    public function setProductosServicios($textOpe, $response, $sucursal, $p_venta)
    {
        try {
            //Obtener solo los datos de la operacion "PRODUCTOS"
            $items = $response[$textOpe] ?? [];
            if (empty($items)) {
                return;
            }
            $user = Auth::check() ? Auth::user()->id : null;
            $company_id = Auth::check() ? Auth::user()->company_id : (Session::get('company_id') ?? null);
            $id_empresa = Session::get('siat_id_empresa') ?? (PosSetting::where('company_id', $company_id)->first()->id_empresa_siat ?? null);

            //Consultar si hay tuplas de la empresa con Sucursal-PuntoVenta, y eliminarlas antes de insertar
            $query = SiatProductoServicio::where('sucursal', $sucursal)->where('codigo_punto_venta', $p_venta);
            if ($company_id) {
                $query->where('company_id', $company_id);
            }
            $query->delete();

            //Insertar los datos en lote
            $now = now();
            $batch = [];
            foreach ($items as $item) {
                $batch[] = [
                    'company_id' => $company_id,
                    'id_empresa' => $id_empresa,
                    'codigo_actividad' => $item['codigoActividad'] ?? ($item['clave'] ?? ''),
                    'codigo_producto' => $item['codigoProducto'] ?? ($item['valor'] ?? ''),
                    'descripcion_producto' => $item['descripcionProducto'] ?? ($item['descripcion'] ?? ''),
                    'usuario_alta' => $user,
                    'sucursal' => $sucursal,
                    'codigo_punto_venta' => $p_venta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 100) {
                    \Illuminate\Support\Facades\DB::table('siat_producto_servicios')->insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                \Illuminate\Support\Facades\DB::table('siat_producto_servicios')->insert($batch);
            }
        } catch (\Throwable $e) {
            Log::error("SIAT setProductosServicios ERROR: " . $e->getMessage());
        }
    }

    //insertar todo lo relacionado a Leyendas de Factura
    public function setLeyendasFactura($textOpe, $response, $sucursal, $p_venta)
    {
        try {
            //Obtener solo los datos de la operacion "LEYENDAS_FACTURA"
            $items = $response[$textOpe] ?? [];
            if (empty($items)) {
                return;
            }
            $user = Auth::check() ? Auth::user()->id : null;
            $company_id = Auth::check() ? Auth::user()->company_id : (Session::get('company_id') ?? null);
            $id_empresa = Session::get('siat_id_empresa') ?? (PosSetting::where('company_id', $company_id)->first()->id_empresa_siat ?? null);

            //Consultar si hay tuplas de la empresa con Sucursal-PuntoVenta, y eliminarlas antes de insertar
            $query = SiatLeyendaFactura::where('sucursal', $sucursal)->where('codigo_punto_venta', $p_venta);
            if ($company_id) {
                $query->where('company_id', $company_id);
            }
            $query->delete();

            //Insertar los datos en lote
            $now = now();
            $batch = [];
            foreach ($items as $item) {
                $batch[] = [
                    'company_id' => $company_id,
                    'id_empresa' => $id_empresa,
                    'codigo_actividad' => $item['codigoActividad'] ?? ($item['clave'] ?? ''),
                    'descripcion_leyenda' => $item['descripcionLeyenda'] ?? ($item['descripcion'] ?? ''),
                    'usuario_alta' => $user,
                    'sucursal' => $sucursal,
                    'codigo_punto_venta' => $p_venta,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 100) {
                    \Illuminate\Support\Facades\DB::table('siat_leyendas_facturas')->insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                \Illuminate\Support\Facades\DB::table('siat_leyendas_facturas')->insert($batch);
            }
        } catch (\Throwable $e) {
            Log::error("SIAT setLeyendasFactura ERROR: " . $e->getMessage());
        }
    }

    //insertar todo lo relacionado a Paramétricas Varios 
    public function setParametricaVarios($operacion, $response, $sucursal, $p_venta)
    {
        try {
            //Obtener solo los datos de la operacion. 
            $textOpe = $this->textOperacion($operacion);
            $items = $response[$textOpe] ?? ($response['ENTITIES'] ?? []);
            if (empty($items) || !is_array($items)) {
                Log::warning("SIAT setParametricaVarios: no items for operation $operacion (key $textOpe)");
                return;
            }

            $user = Auth::check() ? Auth::user()->id : null;
            $company_id = Auth::check() ? Auth::user()->company_id : (Session::get('company_id') ?? null);
            $id_empresa = Session::get('siat_id_empresa') ?? (PosSetting::where('company_id', $company_id)->first()->id_empresa_siat ?? null);

            //Consultar si hay tuplas de la empresa con Sucursal-PuntoVenta-Operacion, y eliminarlas antes de insertar
            $query = SiatParametricaVario::where('sucursal', $sucursal)
                ->where('codigo_punto_venta', $p_venta)
                ->where('tipo_clasificador', $operacion);
            if ($company_id) {
                $query->where('company_id', $company_id);
            }
            $query->delete();

            //Insertar los datos en lote (batch) para máxima velocidad
            $now = now();
            $batch = [];
            foreach ($items as $item) {
                $codigoClasificador = $item['codigoClasificador'] ?? ($item['valor'] ?? null);
                if ($codigoClasificador === null) {
                    continue;
                }
                $batch[] = [
                    'company_id' => $company_id,
                    'id_empresa' => $id_empresa,
                    'codigo_clasificador' => (string)$codigoClasificador,
                    'descripcion' => $item['descripcion'] ?? '',
                    'tipo_clasificador' => $operacion,
                    'usuario_alta' => $user,
                    'usuario_modificacion' => $user,
                    'sucursal' => (string)$sucursal,
                    'codigo_punto_venta' => (string)$p_venta,
                    'estado' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 100) {
                    \Illuminate\Support\Facades\DB::table('siat_parametricas_varios')->insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                \Illuminate\Support\Facades\DB::table('siat_parametricas_varios')->insert($batch);
            }
        } catch (\Throwable $e) {
            Log::error("SIAT setParametricaVarios ERROR: " . $e->getMessage());
        }
    }

    //permite obtener el response a Impuestos.  
    public function getResponseNIT($consultarNIT)
    {
        //{{Url}}/obtencion.codigos/verifica.nit?cuis={{cuis}}&nit=388615026&nitParaVerificacion=469255901&sucursal={{sucursal}}
        $pos_setting = PosSetting::latest()->first();
        $p_venta = SiatPuntoVenta::oldest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/obtencion.codigos/verifica.nit';
        $codigo_cuis = '?cuis=' . $p_venta->codigo_cuis;
        $nit_emisor = '&nit=' . $pos_setting->nit_emisor;
        $nit_consulta = '&nitParaVerificacion=' . $consultarNIT;
        $sucursal = '&sucursal=' . $p_venta->sucursal;
        $query = $codigo_cuis . $nit_emisor . $nit_consulta . $sucursal;

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);
        //entre 200 y 299
        if ($response->successful()) {
            $status = $response->json();
            return $status;
        }
    }


    function textOperacion(string $ope)
    {
        if ($ope === "actividades") {
            return "ACTIVIDADES";
        }
        if ($ope === "actividadesDocumentoSector") {
            return "ACTIVIDADES_DOCUMENTO_SECTOR";
        }
        if ($ope === "productosServicios") {
            return "PRODUCTOS";
        }
        if ($ope === "leyendasFactura") {
            return "LEYENDAS_FACTURA";
        }
        // Operaciones paramétricas
        if ($ope === "tipoDocumentoIdentidad") {
            return "DOCUMENTO_IDENTIDAD";
        }
        if ($ope === "mensajesServicios") {
            return "MENSAJES_SERVICIOS";
        }
        if ($ope === "eventosSignificativos") {
            return "EVENTOS_SIGNIFICATIVOS";
        }
        if ($ope === "motivoAnulacion") {
            return "MOTIVO_ANULACION";
        }
        if ($ope === "paisOrigen") {
            return "PAIS_ORIGEN";
        }
        if ($ope === "tipoDocumentoSector") {
            return "DOCUMENTO_SECTOR";
        }
        if ($ope === "tipoEmision") {
            return "TIPO_EMISION";
        }
        if ($ope === "tipoHabitacion") {
            return "TIPO_HABITACION";
        }
        if ($ope === "tipoMetodoPago") {
            return "TIPO_METODO_PAGO";
        }
        if ($ope === "tipoMoneda") {
            return "TIPO_MONEDA";
        }
        if ($ope === "puntoVenta") {
            return "PUNTO_VENTA";
        }
        if ($ope === "tipoFactura") {
            return "TIPO_FACTURA";
        }
        if ($ope === "unidadMedida") {
            return "UNIDAD_MEDIDA";
        }
        return null;
    }

    /**
     * Resuelve de forma consistente codigoMetodoPago, montoGiftCard, montoTotalSujetoIva y numeroTarjeta
     * para los payloads de emisión de factura SIAT.
     */
    private function resolveSiatGiftCardAndCardFields($data_cliente, $data_gift_card, float $montoTotalConDescuento): array
    {
        $codigoMetodoPago = max(1, (int) ($data_cliente->tipo_metodo_pago ?? 1));
        $desc = strtoupper(trim((string) SiatParametricaVario::where('tipo_clasificador', 'tipoMetodoPago')
            ->where('codigo_clasificador', $codigoMetodoPago)
            ->value('descripcion')));

        $includesGiftCard = ($codigoMetodoPago === 27) || str_contains($desc, 'GIFT');
        $cleanedForCard = preg_replace('/GIFT[\s-]*CARD/', '', $desc);
        $includesCard = in_array($codigoMetodoPago, [2, 4], true)
            || str_contains($cleanedForCard, 'TARJETA')
            || str_contains($cleanedForCard, 'CARD');

        $montoGiftCard = 0.0;
        if ($includesGiftCard) {
            $rawGc = round((float) ($data_gift_card->amount ?? 0), 2);
            $montoGiftCard = min($montoTotalConDescuento, max(0.0, $rawGc));
        }
        $montoSujetoIva = max(0.0, round($montoTotalConDescuento - $montoGiftCard, 2));

        $numeroTarjeta = null;
        if ($includesCard && !empty($data_cliente->numero_tarjeta_credito_debito)) {
            $digits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($digits);
            if ($len >= 13 && $len <= 16) {
                $numeroTarjeta = substr($digits, 0, 4) . str_repeat('0', $len - 8) . substr($digits, -4);
            }
        }

        return [
            'codigoMetodoPago' => $codigoMetodoPago,
            'montoGiftCard' => number_format($montoGiftCard, 2, '.', ''),
            'montoGiftCardFloat' => $montoGiftCard,
            'montoTotalSujetoIva' => number_format($montoSujetoIva, 2, '.', ''),
            'montoTotalSujetoIvaFloat' => $montoSujetoIva,
            'numeroTarjeta' => $numeroTarjeta,
        ];
    }

    public function generarFacturaIndividual($id)
    {
        // $venta_id = 314;
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual';

        Log::info("FACTURACION INDIVIDUAL ESTANDAR - Venta ID: " . $id);

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();

        Log::info('SIAT generarFacturaIndividual: contexto de búsqueda CUFD', [
            'sale_id' => $venta_id,
            'biller_id' => optional($data_biller)->id,
            'sucursal' => optional($data_biller)->sucursal,
            'punto_venta_siat' => optional($data_biller)->punto_venta_siat,
            'punto_venta_encontrado' => (bool) $data_p_venta,
        ]);

        if (!$data_p_venta) {
            Log::error('SIAT generarFacturaIndividual: no se encontró punto de venta SIAT', [
                'sale_id' => $venta_id,
                'biller_id' => optional($data_biller)->id,
                'sucursal' => optional($data_biller)->sucursal,
                'punto_venta_siat' => optional($data_biller)->punto_venta_siat,
            ]);
            return array('mensaje' => 'Error Punto de venta SIAT no encontrado, revise configuración. ', 'status' => false);
        }

        if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();

        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        if (!$data_cliente) {
            return ['mensaje' => 'Error: No se encontraron datos del cliente para esta venta. Contacte al administrador.', 'status' => false];
        }

        $valorDoc = trim((string) ($data_cliente->valor_documento ?? ''));
        if ($valorDoc === '' || $valorDoc === '0' || (int) $valorDoc === 0) {
            Log::warning('SIAT generarFacturaIndividual: numeroDocumento inválido', [
                'sale_id'        => $venta_id,
                'valor_documento' => $data_cliente->valor_documento,
                'tipo_documento'  => $data_cliente->tipo_documento,
            ]);
            return ['mensaje' => 'Error SIAT [1048]: El número de documento del cliente es inválido o está vacío (enviado: 0). Edite la venta e ingrese un NIT o CI válido antes de facturar.', 'status' => false];
        }

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);
        if (!$data_siat_cufd) {
            $ultimos_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                ->orderBy('fecha_registro', 'desc')
                ->limit(3)
                ->get(['id', 'codigo_cufd', 'codigo_control', 'estado', 'fecha_registro'])
                ->toArray();

            Log::error('SIAT generarFacturaIndividual: no existe CUFD activo para el punto de venta', [
                'sale_id' => $venta_id,
                'sucursal' => $data_p_venta->sucursal,
                'codigo_punto_venta' => $data_p_venta->codigo_punto_venta,
                'total_cufd_registrados' => SiatCufd::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->count(),
                'ultimos_cufd' => $ultimos_cufd,
            ]);

            $this->writeSiatDebug('SIAT request abortado antes de envio', [
                'metodo' => __FUNCTION__,
                'endpoint' => $path,
                'url' => $host . $path,
                'sale_id' => $venta_id,
                'sucursal' => $data_p_venta->sucursal,
                'codigo_punto_venta' => $data_p_venta->codigo_punto_venta,
                'motivo' => 'No existe CUFD activo para este punto de venta',
                'total_cufd_registrados' => SiatCufd::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->count(),
            ]);
            return array('mensaje' => 'Error Codigo Control no existe, renovar CUFD. ', 'status' => false);
        }

        Log::info('SIAT generarFacturaIndividual: CUFD activo encontrado', [
            'sale_id' => $venta_id,
            'sucursal' => $data_p_venta->sucursal,
            'codigo_punto_venta' => $data_p_venta->codigo_punto_venta,
            'cufd_id' => $data_siat_cufd->id,
            'codigo_cufd' => $data_siat_cufd->codigo_cufd,
            'codigo_control' => $data_siat_cufd->codigo_control,
            'estado' => $data_siat_cufd->estado,
            'fecha_registro' => $data_siat_cufd->fecha_registro,
        ]);
        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);
        $totalVenta = 0;
        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $unitDefault = Unit::where('is_active', true)
                    ->where(function ($q) {
                        $q->where('codigo_clasificador_siat', 57)
                            ->orWhere('codigo_clasificador_siat', 58);
                    })
                    ->first();
                if ($unitDefault) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $unitDefault->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }
            // Redondear valores leídos de BD por si tienen decimales largos
            $qty_clean = number_format($product_sales->qty, 2, '.', '');
            // En Bolivia la normativa SIAT exige que el precio unitario refleje el valor final con IVA incluido
            $unit_price_final = ($product_sales->qty > 0)
                ? (($product_sales->total + $product_sales->discount) / $product_sales->qty)
                : $product_sales->net_unit_price;
            $price_clean = number_format($unit_price_final, 2, '.', '');
            $subtotal = number_format(($qty_clean * $unit_price_final) - $product_sales->discount, 2, '.', '');
            $totalVenta = $totalVenta + $subtotal;
            log::info("Subtotal: " . number_format($subtotal, 2, '.', ''));
            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $qty_clean,
                "codigoProducto" => (string) $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($price_clean, 2, '.', ''),
                "subTotal" => number_format($subtotal, 2, '.', ''),
                "unidadMedida" => (int) $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        log::info("Total Venta: " . number_format($totalVenta, 2, '.', ''));
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }

        $periodoFacturado = trim((string) ($data_cliente->glosa_periodo_facturado ?? ''));
        if ($periodoFacturado === '' && !empty($data_cliente->mes) && !empty($data_cliente->gestion)) {
            $periodoFacturado = trim((string) $data_cliente->mes) . '/' . trim((string) $data_cliente->gestion);
        }
        
        $montoTotalConDescuento = max(0, round((float) $totalVenta - (float) ($data_venta->order_discount ?? 0), 2));
        $paymentFields = $this->resolveSiatGiftCardAndCardFields($data_cliente, $data_gift_card, $montoTotalConDescuento);

        // Construir data_body base
        $data_body = [
            'codigoControl' => $data_siat_cufd->codigo_control,
            'codigoDocumento' => (int) $data_cliente->codigo_documento_sector,
            'codigoPuntoVenta' => (int) $data_siat_cufd->codigo_punto_venta,
            'cuis' => $data_p_venta->codigo_cuis,
            'nit' => (int) $pos_setting->nit_emisor,
            'sucursal' => (int) $data_siat_cufd->sucursal,
            'formatoFactura' => $tipo_impresion,
            'adicionales' => $listAdicionales,
            'factura' => [
                'nitEmisor' => (int) $pos_setting->nit_emisor,
                'razonSocialEmisor' => $pos_setting->razon_social_emisor,
                'direccion' => $data_siat_cufd->direccion,
                'fechaEmision' => "",
                'leyenda' => $data_leyenda->descripcion_leyenda,
                'montoGiftCard' => $paymentFields['montoGiftCard'],
                'montoTotal' => number_format($montoTotalConDescuento, 2, '.', ''),
                'montoTotalMoneda' => number_format($montoTotalConDescuento, 2, '.', ''),
                'montoTotalSujetoIva' => $paymentFields['montoTotalSujetoIva'],
                "codigoMetodoPago" => $paymentFields['codigoMetodoPago'],
                "municipio" => $data_sucursal->ciudad_municipio,

                "nombreRazonSocial" => $data_cliente->razon_social,
                "numeroDocumento" => $data_cliente->valor_documento,
                "numeroFactura" => (int) $data_cliente->nro_factura,
                "numeroTarjeta" => $paymentFields['numeroTarjeta'],
                "telefono" => $data_sucursal->telefono,
                "tipoCambio" => 1,
                "usuario" => $data_cliente->usuario,
                "cafc" => "",
                "codigoCliente" => $data_cliente->codigofijo,
                "email" => $data_cliente->email,

                "periodoFacturado" => $data_cliente->glosa_periodo_facturado,
                "codigoDocumentoSector" => (int) $data_cliente->codigo_documento_sector,
                "codigoExcepcion" => (int) $data_cliente->codigo_excepcion,
                "codigoMoneda" => 1,
                "codigoPuntoVenta" => (int) $data_siat_cufd->codigo_punto_venta,
                "codigoSucursal" => (int) $data_siat_cufd->sucursal,
                "codigoTipoDocumentoIdentidad" => max(1, (int) $data_cliente->tipo_documento),
                "complemento" => $complemento,
                "cuf" => "",
                "cufd" => "",
                "descuentoAdicional" => number_format($data_venta->order_discount, 2, '.', ''),
                "detalle" => $data_product_sales,
            ]
        ];
        
        // Solo enviar CUFD cuando NO esté en modo centralizado
        if (($pos_setting->cufd_centralizado ?? 0) == 0) {
            $data_body['cufd'] = $data_siat_cufd->codigo_cufd;
        }
        
        Log::info('SIAT request facturacion', [
            'metodo' => __FUNCTION__,
            'endpoint' => $path,
            'url' => $host . $path,
            'payload' => $data_body,
        ]);
        $this->writeSiatDebug('SIAT request facturacion', [
            'metodo' => __FUNCTION__,
            'endpoint' => $path,
            'url' => $host . $path,
            'payload' => $data_body,
        ]);
        Log::info("Body => " . json_encode($data_body));
        
        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path, $data_body);
            
            $http_status = $response->status();
        } catch (\Exception $e) {
            Log::error("ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return array('mensaje' => 'Error de conexión con servidor SIAT: ' . $e->getMessage(), 'status' => false);
        }

        $respuesta = array();

        if ($response->successful()) {
            $data_json = $response->json();
            
            // Log de respuesta exitosa
            $data_json_log = $data_json;
            if (isset($data_json_log['xmlfactura'])) {
                $data_json_log['xmlfactura'] = '[XML_OMITIDO]';
            }
            
            Log::info("Response => " . json_encode($data_json_log, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            $update_customer_sale->codigo_recepcion = $data_json['codigo_recepcion'];
            $update_customer_sale->cuf = $data_json['cuf'];
            $update_customer_sale->codigo_cufd = $data_siat_cufd->codigo_cufd;
            $update_customer_sale->xml = $data_json['xmlfactura'];
            $update_customer_sale->estado_factura = "VIGENTE";
            $update_customer_sale->save();
            
            $msj = "Venta Facturada correctamente";
            $respuesta = array('mensaje' => $msj, 'status' => true);
        } else{
            $http_status = $response->status();
            $response_body = $response->body();
            
            try {
                $error = $response->json();
            } catch (\Exception $e) {
                $error = ['status' => $http_status, 'raw_response' => $response_body];
            }
            
            $titulo_error = $error['status'] ?? $http_status;
            $error_info = "";
            
            if ($titulo_error == 500) {
                $error_info = "Tipo Error: ERROR INTERNO DEL SERVIDOR (500)";
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'] ?? [];
                $descripcion = "";
                $detalle_errores = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    $detalle_errores .= "\n  - " . $mensaje['codigo'] . ": " . $mensaje['descripcion'];
                }
                $error_info = "Tipo Error: BAD REQUEST (400)" . $detalle_errores;
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            } elseif ($titulo_error == 404) {
                $error_info = "Tipo Error: SERVICIO NO ENCONTRADO (404)";
                $respuesta = array('mensaje' => 'Servicio no encontrado, contacte con soporte. ', 'status' => false);
            } else {
                $error_info = "Tipo Error: DESCONOCIDO (" . $titulo_error . ")";
                $respuesta = array('mensaje' => 'Error en respuesta de servicio, contacte con soporte. ', 'status' => false);
            }
            
            Log::error("HTTP Status: " . $http_status);
            Log::error("Response => " . json_encode($error, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        return $respuesta;
    }

    public function generarFacturaIndividualComisionista($id)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        if (!Session::get('token_siat')) {
            $this->getToken();
        }
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual.comisionista';

        Log::info("FACTURACION COMISIONISTA - Venta ID: " . $venta_id);

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        
        // MODO COMISIONISTA: En modo centralizado NO se busca CUFD en BD local
        // El CUFD es gestionado por el servidor central
        
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $totalVenta = 0;
        $data_gift_card = new Payment();
        $data_product_sales = [];

        // obteniendo los productos vendidos
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)
                        ->where('tipo_clasificador', 'unidadMedida')
                        ->first();
                }
            } else {
                $unitDefault = Unit::where('is_active', true)
                    ->where(function ($q) {
                        $q->where('codigo_clasificador_siat', 57)
                            ->orWhere('codigo_clasificador_siat', 58);
                    })
                    ->first();

                if ($unitDefault) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $unitDefault->codigo_clasificador_siat)
                        ->where('tipo_clasificador', 'unidadMedida')
                        ->first();
                }
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }

            // Redondear valores leídos de BD por si tienen decimales largos
            $qty_clean = number_format($product_sales->qty, 2, '.', '');
            // En Bolivia la normativa SIAT exige que el precio unitario refleje el valor final con IVA incluido
            $unit_price_final = ($product_sales->qty > 0)
                ? (($product_sales->total + $product_sales->discount) / $product_sales->qty)
                : $product_sales->net_unit_price;
            $price_clean = number_format($unit_price_final, 2, '.', '');
            $subtotal = number_format(($qty_clean * $unit_price_final) - $product_sales->discount, 2, '.', '');
            $totalVenta = $totalVenta + $subtotal;

            // Construir detalle según formato SIAT
            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product && $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $qty_clean,
                "codigoProducto" => $info_product ? (string) $info_product->code : "",
                "codigoProductoSin" => $info_product && $info_product->codigo_producto_servicio ? (string) $info_product->codigo_producto_servicio : "83141",
                "descripcion" => ($info_product ? $info_product->name : "") . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($price_clean, 2, '.', ''),
                "subTotal" => number_format($subtotal, 2, '.', ''),
                "unidadMedida" => (string) $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }

        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }

        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }

        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }

        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }

        $online = ($pos_setting->codigo_emision ?? 1) == 1;

        $montoTotalConDescuentoCom = max(0, round((float) $totalVenta - (float) ($data_venta->order_discount ?? 0), 2));
        $paymentFieldsCom = $this->resolveSiatGiftCardAndCardFields($data_cliente, $data_gift_card, $montoTotalConDescuentoCom);

        // Construir JSON limpio según especificación SIAT
        $data_body = [
            'nit' => (int) $pos_setting->nit_emisor,
            'sucursal' => (int) $data_p_venta->sucursal,
            'adicionales' => $listAdicionales,
            'codigoDocumento' => (int) $data_cliente->codigo_documento_sector,
            'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
            'factura' => [
                'nitEmisor' => (int) $pos_setting->nit_emisor,
                'codigoCliente' => (string) $data_cliente->codigofijo,
                'codigoDocumentoSector' => (int) $data_cliente->codigo_documento_sector,
                'codigoExcepcion' => (int) $data_cliente->codigo_excepcion,
                'codigoMetodoPago' => $paymentFieldsCom['codigoMetodoPago'],
                'codigoMoneda' => 1,
                'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
                'codigoSucursal' => (int) $data_p_venta->sucursal,
                'codigoTipoDocumentoIdentidad' => max(1, (int) $data_cliente->tipo_documento),
                'complemento' => $complemento,
                'descuentoAdicional' => number_format($data_venta->order_discount, 2, '.', ''),
                'domicilioCliente' => "",
                'email' => $data_cliente->email,
                'montoGiftCard' => $paymentFieldsCom['montoGiftCard'],
                'montoTotal' => number_format($montoTotalConDescuentoCom, 2, '.', ''),
                'montoTotalMoneda' => number_format($montoTotalConDescuentoCom, 2, '.', ''),
                'montoTotalOriginal' => number_format($montoTotalConDescuentoCom, 2, '.', ''),
                'montoTotalSujetoIva' => $paymentFieldsCom['montoTotalSujetoIva'],
                'nombreRazonSocial' => $data_cliente->razon_social,
                'numeroDocumento' => $data_cliente->valor_documento,
                'numeroTarjeta' => $paymentFieldsCom['numeroTarjeta'],
                'telefono' => $data_sucursal->telefono,
                'tipoCambio' => 1,
                'usuario' => $data_cliente->usuario,
                'detalle' => $data_product_sales,
            ]
        ];

        // Preparar datos para el log (el data_body ya está limpio)
        $data_body_log = $data_body;

        $url_completa = $host . $path;
        Log::info('SIAT request facturacion', [
            'metodo' => __FUNCTION__,
            'endpoint' => $path,
            'url' => $url_completa,
            'payload' => $data_body,
        ]);
        $this->writeSiatDebug('SIAT request facturacion', [
            'metodo' => __FUNCTION__,
            'endpoint' => $path,
            'url' => $url_completa,
            'payload' => $data_body,
        ]);
        Log::info("Body => " . json_encode($data_body));

        try {
            $response = Http::timeout(90)->withHeaders([
                'Authorization' => $bearer,
            ])->post($url_completa, $data_body);

            $http_status = $response->status();
            
        } catch (\Exception $e) {
            Log::error("ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return array(
                'mensaje' => 'Error de conexión con servidor SIAT: ' . $e->getMessage(),
                'status' => false
            );
        }

        $respuesta = array();

        if ($response->successful()) {
            $data_json = $response->json();
            
            // Log de respuesta exitosa sin XML
            $data_json_log = $data_json;
            if (isset($data_json_log['xmlfactura'])) {
                $data_json_log['xmlfactura'] = '[XML_OMITIDO]';
            }
            if (isset($data_json_log['xml_factura'])) {
                $data_json_log['xml_factura'] = '[XML_OMITIDO]';
            }
            
            Log::info("Response => " . json_encode($data_json_log, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            
            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();

            if (isset($data_json['codigo_recepcion'])) {
                $update_customer_sale->codigo_recepcion = $data_json['codigo_recepcion'];
            }
            if (isset($data_json['cuf'])) {
                $update_customer_sale->cuf = $data_json['cuf'];
            }

            // En modo comisionista, el número de factura lo asigna el servidor central
            // y viene en la respuesta: debe prevalecer sobre el correlativo local, ya que
            // es el número que luego se usará para generar la nota de crédito/débito.
            if (isset($data_json['nro_factura'])) {
                if ((int) $data_json['nro_factura'] !== (int) $update_customer_sale->nro_factura) {
                    Log::warning('SIAT generarFacturaIndividualComisionista: nro_factura local difiere del asignado por el servidor central', [
                        'sale_id' => $data_cliente->sale_id,
                        'nro_factura_local' => $update_customer_sale->nro_factura,
                        'nro_factura_central' => $data_json['nro_factura'],
                    ]);
                }
                $update_customer_sale->nro_factura = (int) $data_json['nro_factura'];
            }

            // En modo comisionista, NO guardamos codigo_cufd local porque es gestionado centralmente
            // El servidor central maneja el CUFD
            if (isset($data_json['xmlfactura'])) {
                $update_customer_sale->xml = $data_json['xmlfactura'];
            }
            $update_customer_sale->estado_factura = "VIGENTE";
            $update_customer_sale->save();

            $msj = "Venta Facturada correctamente";
            $respuesta = array('mensaje' => $msj, 'status' => true);
            if (isset($data_json['nro_factura'])) {
                // Número asignado por el servidor central: el llamador debe resincronizar
                // el correlativo local de SiatPuntoVenta con este valor.
                $respuesta['nro_factura_central'] = (int) $data_json['nro_factura'];
            }
        } else {
            $http_status = $response->status();
            $response_body = $response->body();

            try {
                $error = $response->json();
            } catch (\Exception $e) {
                $error = ['raw_response' => $response_body];
            }
            
            Log::error("HTTP Status: " . $http_status);
            Log::error("Response => " . json_encode($error, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            
            $titulo_error = $error['status'] ?? $http_status;
            
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor SIAT. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'] ?? [];
                $descripcion = "";
                
                foreach ($mensajes_error as $index => $mensaje) {
                    $codigo_msg = $mensaje['codigo'] ?? 'N/A';
                    $desc_msg = $mensaje['descripcion'] ?? 'N/A';
                    $descripcion .= " [" . $codigo_msg . ": " . $desc_msg . "]";
                }
                
                $msj = 'Problemas con la facturación SIAT. Error ' . $titulo_error . ':' . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => 'Servicio no encontrado en SIAT, contacte con soporte. ', 'status' => false);
            } else {
                $respuesta = array('mensaje' => 'Error en respuesta de servicio SIAT (código ' . $titulo_error . '), contacte con soporte. ', 'status' => false);
            }
        }

        return $respuesta;
    }

    public function generarFacturaIndividualOffline($id, $codigoEvento)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual.offline/gestionada';

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();

        $modo_centralizado = ($pos_setting->cufd_centralizado ?? 0) == 1;
        $data_siat_cufd = null;

        if (!$modo_centralizado) {
            if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }

            $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                ->where('estado', true)
                ->orderBy('fecha_registro', 'desc')
                ->first();

            if (!$data_siat_cufd) {
                $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->orderBy('fecha_registro', 'desc')
                    ->first();
            }

            if (!$data_siat_cufd) {
                return [
                    'mensaje' => 'Error SIAT: No existe un CUFD registrado para este punto de venta. Por favor sincronice o renueve el CUFD antes de facturar en modo offline.',
                    'status' => false
                ];
            }
        }

        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        $totalVenta = 0;
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }

            $qty_clean = number_format($product_sales->qty, 2, '.', '');
            $unit_price_final = ($product_sales->qty > 0)
                ? (($product_sales->total + $product_sales->discount) / $product_sales->qty)
                : $product_sales->net_unit_price;
            $price_clean = number_format($unit_price_final, 2, '.', '');
            $subtotal = number_format(($qty_clean * $unit_price_final) - $product_sales->discount, 2, '.', '');
            $totalVenta += $subtotal;

            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $product_sales->qty,
                "codigoProducto" => $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => $price_clean,
                "subTotal" => $subtotal,
                "unidadMedida" => $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        $codigo_cafc = "";
        if ($codigoEvento > 4) {
            $data_credencial_cafc = CredencialCafc::where('sucursal', $data_cliente->sucursal)
                ->where('codigo_punto_venta', $data_cliente->codigo_punto_venta)
                ->where('codigo_documento_sector', $data_cliente->codigo_documento_sector)
                ->where('is_active', true)
                ->first();

            $codigo_cafc = $data_credencial_cafc ? $data_credencial_cafc->codigo_cafc : "";
            $nro_literal_factura = $data_cliente->nro_factura_manual;
            $fecha_emision = $data_cliente->fecha_manual;
        } else {
            $nro_literal_factura = $data_cliente->nro_factura;
            $fecha_emision = "";
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }

        $montoTotalConDescuentoOff = max(0, round((float) $totalVenta - (float) ($data_venta->order_discount ?? 0), 2));
        $paymentFieldsOff = $this->resolveSiatGiftCardAndCardFields($data_cliente, $data_gift_card, $montoTotalConDescuentoOff);

        // Construir data_body según la especificación del nuevo endpoint gestionado
        $data_body = [
            'nit' => (int) $pos_setting->nit_emisor,
            'codigoDocumento' => (string) $data_cliente->codigo_documento_sector,
            'sucursal' => (int) $data_p_venta->sucursal,
            'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
            'factura' => [
                'nombreRazonSocial' => (string) $data_cliente->razon_social,
                'codigoTipoDocumentoIdentidad' => max(1, (int) $data_cliente->tipo_documento),
                'numeroDocumento' => (string) $data_cliente->valor_documento,
                'complemento' => (string) $complemento,
                'codigoCliente' => (string) $data_cliente->codigofijo,
                'codigoMetodoPago' => $paymentFieldsOff['codigoMetodoPago'],
                'numeroTarjeta' => $paymentFieldsOff['numeroTarjeta'],
                'montoTotal' => (float) number_format($montoTotalConDescuentoOff, 2, '.', ''),
                'codigoMoneda' => 1,
                'email' => (string) ($data_cliente->email ?? ''),
                'codigoSucursal' => (int) $data_p_venta->sucursal,
                'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
                'montoGiftCard' => $paymentFieldsOff['montoGiftCard'],
                'montoTotalMoneda' => (float) number_format($montoTotalConDescuentoOff, 2, '.', ''),
                'montoTotalSujetoIva' => $paymentFieldsOff['montoTotalSujetoIva'],
                'descuentoAdicional' => (float) number_format($data_venta->order_discount, 2, '.', ''),
                'tipoCambio' => 1,
                'usuario' => (string) ($data_cliente->usuario ?? (Auth::user() ? Auth::user()->name : 'admin')),
                'cafc' => (string) $codigo_cafc,
                'codigoDocumentoSector' => (int) $data_cliente->codigo_documento_sector,
                'codigoExcepcion' => (int) ($data_cliente->codigo_excepcion ?? 0),
                'detalle' => $data_product_sales,
            ],
            'adicionales' => $listAdicionales,
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $data_body);
        log::info("URL => " . $host . $path);
        log::info("Body => " . json_encode($data_body));
        log::info("El response es => " . $response);

        $respuesta = array();

        if ($response->successful()) {
            $data_json = $response->json();
            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            if ($update_customer_sale) {
                $update_customer_sale->cuf = $data_json['cuf'] ?? '';
                $update_customer_sale->codigo_cufd = $data_json['CUFD'] ?? $data_json['cufd'] ?? '';
                $update_customer_sale->xml = $data_json['xmlfactura'] ?? '';
                if (!empty($data_json['nro_factura'])) {
                    $update_customer_sale->nro_factura = $data_json['nro_factura'];
                }
                if ($pos_setting->codigo_emision == 1) {
                    $update_customer_sale->estado_factura = "CONTINGENCIA";
                    $msj = "Venta Facturada correctamente en modo Contingencia";
                } else {
                    $update_customer_sale->estado_factura = "MASIVO";
                    $msj = "Venta Facturada correctamente en modo Masivo";
                }
                $update_customer_sale->save();
            } else {
                $msj = "Venta Facturada correctamente en modo Contingencia";
            }

            $respuesta = array(
                'mensaje' => $msj,
                'status' => true,
                'nro_factura_central' => $data_json['nro_factura'] ?? null
            );
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'];
                log::warning("mensajes de Error => " . json_encode($mensajes_error));
                $descripcion = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    log::info($descripcion);
                }
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, operación_generarFacturaIndividualOffline => ');
            log::warning($error);
        }
        return $respuesta;
    }

    public function generarFacturaServicioBasicoOffline($id, $codigoEvento)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual.offline/gestionada';

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if ($data_cliente->codigo_documento_sector == 13) {
                $info_product->price = $info_product->price - $data_cliente->monto_descuento_ley_1886 - $data_cliente->monto_descuento_tarifa_dignidad;
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }

            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $product_sales->qty,
                "codigoProducto" => $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($product_sales->net_unit_price, 2, '.', ''),
                "subTotal" => number_format($product_sales->total, 2, '.', ''),
                "unidadMedida" => $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        if ($data_cliente->beneficiario_ley_1886 == null) {
            $data_cliente->beneficiario_ley_1886 = 0;
        }
        $codigo_cafc = "";
        if ($codigoEvento > 4) {
            $data_credencial_cafc = CredencialCafc::where('sucursal', $data_cliente->sucursal)
                ->where('codigo_punto_venta', $data_cliente->codigo_punto_venta)
                ->where('codigo_documento_sector', $data_cliente->codigo_documento_sector)
                ->where('is_active', true)
                ->first();

            $codigo_cafc = $data_credencial_cafc->codigo_cafc;
            $nro_literal_factura = $data_cliente->nro_factura_manual;
            $fecha_emision = $data_cliente->fecha_manual;
        } else {
            $nro_literal_factura = $data_cliente->nro_factura;
            $fecha_emision = "";
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }

        // Construir data_body según la especificación del nuevo endpoint gestionado
        $data_body = [
            'nit' => (int) $pos_setting->nit_emisor,
            'codigoDocumento' => (string) $data_cliente->codigo_documento_sector,
            'sucursal' => (int) $data_p_venta->sucursal,
            'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
            'factura' => [
                'nombreRazonSocial' => (string) $data_cliente->razon_social,
                'codigoTipoDocumentoIdentidad' => max(1, (int) $data_cliente->tipo_documento),
                'numeroDocumento' => (string) $data_cliente->valor_documento,
                'complemento' => (string) $complemento,
                'codigoCliente' => (string) $data_cliente->codigofijo,
                'codigoMetodoPago' => max(1, (int) $data_cliente->tipo_metodo_pago),
                'numeroTarjeta' => $nro_tarjeta,
                'montoTotal' => (float) number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva), 2, '.', ''),
                'codigoMoneda' => 1,
                'email' => (string) ($data_cliente->email ?? ''),
                'codigoSucursal' => (int) $data_p_venta->sucursal,
                'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
                'montoGiftCard' => (float) number_format($data_gift_card->amount, 2, '.', ''),
                'montoTotalMoneda' => (float) number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva), 2, '.', ''),
                'montoTotalSujetoIva' => (float) number_format(($data_venta->grand_total - $data_gift_card->amount + $data_cliente->ajuste_sujeto_iva), 2, '.', ''),
                'descuentoAdicional' => (float) number_format($data_venta->order_discount, 2, '.', ''),
                'tipoCambio' => 1,
                'usuario' => (string) ($data_cliente->usuario ?? (Auth::user() ? Auth::user()->name : 'admin')),
                'cafc' => (string) $codigo_cafc,
                'codigoDocumentoSector' => (int) $data_cliente->codigo_documento_sector,
                'codigoExcepcion' => (int) ($data_cliente->codigo_excepcion ?? 0),
                'periodoFacturado' => $periodoFacturado !== '' ? $periodoFacturado : null,
                'mes' => $data_cliente->mes,
                'gestion' => $data_cliente->gestion,
                'ciudad' => $data_cliente->ciudad,
                'zona' => $data_cliente->zona,
                'categoria' => $data_cliente->categoria,
                'numeroMedidor' => $data_cliente->numero_medidor,
                'lecturaMedidorAnterior' => $data_cliente->lectura_medidor_anterior,
                'lecturaMedidorActual' => $data_cliente->lectura_medidor_actual,
                'domicilioCliente' => $data_cliente->domicilio_cliente,
                'consumoPeriodo' => $data_cliente->consumo_periodo,
                'beneficiarioLey1886' => $data_cliente->beneficiario_ley_1886,
                'montoDescuentoLey1886' => 0 + $data_cliente->monto_descuento_ley_1886,
                'montoDescuentoTarifaDignidad' => 0 + $data_cliente->monto_descuento_tarifa_dignidad,
                'tasaAseo' => $data_cliente->tasa_aseo,
                'tasaAlumbrado' => $data_cliente->tasa_alumbrado,
                'otrasTasas' => $data_cliente->otras_tasas,
                'ajusteNoSujetoIva' => $data_cliente->ajuste_no_sujeto_iva,
                'detalleAjusteNoSujetoIva' => $data_cliente->detalle_ajuste_no_sujeto_iva,
                'ajusteSujetoIva' => $data_cliente->ajuste_sujeto_iva,
                'detalleAjusteSujetoIva' => $data_cliente->detalle_ajuste_sujeto_iva,
                'otrosPagosNoSujetoIva' => 0 + $data_cliente->otros_pagos_no_sujeto_iva,
                'detalleOtrosPagosNoSujetoIva' => $data_cliente->detalle_otros_pagos_no_sujeto_iva,
                'detalle' => $data_product_sales,
            ],
            'adicionales' => $listAdicionales,
        ];
        
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $data_body);
        log::info("URL => " . $host . $path);
        log::info("Body => " . json_encode($data_body));

        $respuesta = array();
        if ($response->successful()) {
            $data_json = $response->json();
            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            if ($update_customer_sale) {
                $update_customer_sale->cuf = $data_json['cuf'] ?? '';
                $update_customer_sale->codigo_cufd = $data_json['CUFD'] ?? $data_json['cufd'] ?? '';
                $update_customer_sale->xml = $data_json['xmlfactura'] ?? '';
                if (!empty($data_json['nro_factura'])) {
                    $update_customer_sale->nro_factura = $data_json['nro_factura'];
                }
                if ($pos_setting->codigo_emision == 1) {
                    $update_customer_sale->estado_factura = "CONTINGENCIA";
                    $msj = "Venta Facturada correctamente en modo Contingencia";
                } else {
                    $update_customer_sale->estado_factura = "MASIVO";
                    $msj = "Venta Facturada correctamente en modo Masivo";
                }
                $update_customer_sale->save();
            } else {
                $msj = "Venta Facturada correctamente en modo Contingencia";
            }
            $totalGrand = ($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva);
            $data_venta->total_price = $totalGrand;
            $data_venta->grand_total = $totalGrand;
            $data_venta->paid_amount = $totalGrand;
            $data_venta->save();

            $respuesta = array(
                'mensaje' => $msj,
                'status' => true,
                'nro_factura_central' => $data_json['nro_factura'] ?? null
            );
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'];
                log::warning("mensajes de Error => " . json_encode($mensajes_error));
                $descripcion = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    log::info($descripcion);
                }
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, operacion_generarFacturaServicioBasicoOffline => ');
            log::warning($error);
        }
        return $respuesta;
    }

    public function generarFacturaAlquilerOffline($id, $codigoEvento)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual.offline/gestionada';

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();

        $modo_centralizado = ($pos_setting->cufd_centralizado ?? 0) == 1;
        $data_siat_cufd = null;

        if (!$modo_centralizado) {
            if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }

            $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                ->where('estado', true)
                ->orderBy('fecha_registro', 'desc')
                ->first();

            if (!$data_siat_cufd) {
                $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->orderBy('fecha_registro', 'desc')
                    ->first();
            }

            if (!$data_siat_cufd) {
                return [
                    'mensaje' => 'Error SIAT: No existe un CUFD registrado para este punto de venta. Por favor sincronice o renueve el CUFD antes de facturar en modo offline.',
                    'status' => false
                ];
            }
        }
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $product_sales->qty,
                "codigoProducto" => $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($info_product->price, 2, '.', ''),
                "subTotal" => number_format($product_sales->total, 2, '.', ''),
                "unidadMedida" => $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        $codigo_cafc = "";
        if ($codigoEvento > 4) {
            $data_credencial_cafc = CredencialCafc::where('sucursal', $data_cliente->sucursal)
                ->where('codigo_punto_venta', $data_cliente->codigo_punto_venta)
                ->where('codigo_documento_sector', $data_cliente->codigo_documento_sector)
                ->where('is_active', true)
                ->first();

            $codigo_cafc = $data_credencial_cafc->codigo_cafc;
            $nro_literal_factura = $data_cliente->nro_factura_manual;
            $fecha_emision = $data_cliente->fecha_manual;
        } else {
            $nro_literal_factura = $data_cliente->nro_factura;
            $fecha_emision = "";
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }
        // Construir data_body según la especificación del nuevo endpoint gestionado
        $data_body = [
            'nit' => (int) $pos_setting->nit_emisor,
            'codigoDocumento' => (string) $data_cliente->codigo_documento_sector,
            'sucursal' => (int) $data_p_venta->sucursal,
            'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
            'factura' => [
                'nombreRazonSocial' => (string) $data_cliente->razon_social,
                'codigoTipoDocumentoIdentidad' => max(1, (int) $data_cliente->tipo_documento),
                'numeroDocumento' => (string) $data_cliente->valor_documento,
                'complemento' => (string) $complemento,
                'codigoCliente' => (string) ($data_cliente->codigofijo ?? $data_cliente->customer_id),
                'codigoMetodoPago' => max(1, (int) $data_cliente->tipo_metodo_pago),
                'numeroTarjeta' => $nro_tarjeta,
                'montoTotal' => (float) number_format($data_venta->grand_total, 2, '.', ''),
                'codigoMoneda' => 1,
                'email' => (string) ($data_cliente->email ?? ''),
                'codigoSucursal' => (int) $data_p_venta->sucursal,
                'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
                'montoGiftCard' => (float) number_format($data_gift_card->amount, 2, '.', ''),
                'montoTotalMoneda' => (float) number_format($data_venta->grand_total, 2, '.', ''),
                'montoTotalSujetoIva' => (float) number_format(($data_venta->grand_total - $data_gift_card->amount), 2, '.', ''),
                'descuentoAdicional' => (float) number_format($data_venta->order_discount, 2, '.', ''),
                'tipoCambio' => 1,
                'usuario' => (string) ($data_cliente->usuario ?? (Auth::user() ? Auth::user()->name : 'admin')),
                'cafc' => (string) $codigo_cafc,
                'periodoFacturado' => $data_cliente->glosa_periodo_facturado,
                'codigoDocumentoSector' => (int) $data_cliente->codigo_documento_sector,
                'codigoExcepcion' => (int) ($data_cliente->codigo_excepcion ?? 0),
                'detalle' => $data_product_sales,
            ],
            'adicionales' => $listAdicionales,
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $data_body);
        log::info("URL => " . $host . $path, $data_body);
        log::info("Body => " . json_encode($data_body));

        $respuesta = array();

        if ($response->successful()) {
            $data_json = $response->json();
            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            if ($update_customer_sale) {
                $update_customer_sale->cuf = $data_json['cuf'] ?? '';
                $update_customer_sale->codigo_cufd = $data_json['CUFD'] ?? $data_json['cufd'] ?? '';
                $update_customer_sale->xml = $data_json['xmlfactura'] ?? '';
                if (!empty($data_json['nro_factura'])) {
                    $update_customer_sale->nro_factura = $data_json['nro_factura'];
                }
                if ($pos_setting->codigo_emision == 1) {
                    $update_customer_sale->estado_factura = "CONTINGENCIA";
                    $msj = "Venta Facturada correctamente en modo Contingencia";
                } else {
                    $update_customer_sale->estado_factura = "MASIVO";
                    $msj = "Venta Facturada correctamente en modo Masivo";
                }
                $update_customer_sale->save();
            } else {
                $msj = "Venta Facturada correctamente en modo Contingencia";
            }

            $respuesta = array(
                'mensaje' => $msj,
                'status' => true,
                'nro_factura_central' => $data_json['nro_factura'] ?? null
            );
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'];
                log::warning("mensajes de Error => " . json_encode($mensajes_error));
                $descripcion = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    log::info($descripcion);
                }
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, operacion_generarFacturaAlquilerOffline => ');
            log::warning($error);
        }
        return $respuesta;
    }

    // funcion para anular solo una venta facturada
    public function anularFactura($id, $motivo_anulacion_id, $tipo_id, $codigo_punto_venta, $sucursal)
    {
        // $venta_id = 319;
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/anula.factura.gestionado';

        Log::info("anularFactura - Venta ID: " . $id . " - Endpoint: " . $host . $path);

        if ($tipo_id) {
            // $id es el CUF
            $cuf = $id;
            $venta_facturada = CustomerSale::where('cuf', $id)->first(['sale_id', 'cuf', 'nro_factura', 'estado_factura']);
            if ($venta_facturada) {
                $venta_id = $venta_facturada->sale_id;
            }
        } else {
            // $id es el sale_id
            $venta_facturada = CustomerSale::where('sale_id', $venta_id)->first(['sale_id', 'cuf', 'nro_factura', 'estado_factura']);
            $cuf = $venta_facturada->cuf ?? null;
        }

        $body = [
            'codigoMotivoAnulacion' => $motivo_anulacion_id,
            'codigoPuntoVenta' => $codigo_punto_venta,
            'sucursal' => $sucursal,
            'cuf' => $cuf,
            'nit' => $pos_setting->nit_emisor,
        ];

        Log::info("anularFactura - URL => " . $host . $path);
        Log::info("anularFactura - Body => " . json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path, $body);

            $http_status = $response->status();
            Log::info("anularFactura - HTTP Status => " . $http_status);
            Log::info("anularFactura - Response => " . $response->body());

        } catch (\Exception $e) {
            Log::error("anularFactura - ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return array('mensaje' => 'Error de conexión: ' . $e->getMessage(), 'estado' => false);
        }

        // procedemos a cambiar el estado de la factura de VIGENTE -> ANULADO
        $nro_factura_msj = $venta_facturada->nro_factura ?? null;

        if ($response->successful()) {
            $data_response = $response->json();

            // UPDATE directo: no depende de PK cargada en el modelo
            $campos_anulacion = [
                'estado_factura' => 'ANULADO',
                'cuf'            => null,
                'codigo_cufd'    => null,
            ];

            if ($cuf) {
                $rows = CustomerSale::where('cuf', $cuf)->update($campos_anulacion);
                Log::info("anularFactura - ANULADO en customer_sales por cuf={$cuf} | rows={$rows}");
            } elseif ($venta_id) {
                $rows = CustomerSale::where('sale_id', $venta_id)->update($campos_anulacion);
                Log::info("anularFactura - ANULADO en customer_sales fallback por sale_id={$venta_id} | rows={$rows}");
            }

            $msj = 'Factura Nro. ' . ($nro_factura_msj ?? 'N/A') . '\n Estado: ' . $data_response['codigo_estado'] . ' - ' . $data_response['codigo_descripcion'];

            $respuesta = array('mensaje' => $msj, 'estado' => true);
        } else {
            $http_status = $response->status();
            $error = $response->json();

            $titulo_error = $error['status'] ?? $http_status;
            $error_info = "";

            if ($titulo_error == 500) {
                $error_info = "Tipo Error: INTERNO DEL SERVIDOR (500)";
                $msj = 'Error interno del servidor.';
                $respuesta = array('mensaje' => $msj, 'estado' => false);
            } elseif ($titulo_error == 400) {
                $data_response = $error['mensajesRecepcion'][0] ?? ['codigo' => 'N/A', 'descripcion' => 'Error desconocido'];
                $error_info = "Tipo Error: BAD REQUEST (400)
Código: " . $data_response['codigo'] . "
Descripción: " . $data_response['descripcion'];

                $msj = 'Factura Nro. ' . ($nro_factura_msj ?? 'N/A') . '\n Estado: ' . $data_response['codigo'] . ' - ' . $data_response['descripcion'];
                $respuesta = array('mensaje' => $msj, 'estado' => false);
            } else {
                $error_info = "Tipo Error: DESCONOCIDO (" . $titulo_error . ")";
                $msj = 'Error en anulación de factura';
                $respuesta = array('mensaje' => $msj, 'estado' => false);
            }

            Log::error("anularFactura - " . $error_info);

            Session::flash('info', $msj);
        }
        return $respuesta;
    }

    /**
     * Resuelve credenciales y contexto multitenant del tenant activo para revertir anulación en SIAT.
     */
    protected function resolverContextoReversionAnulacion($cuf, $codigoPuntoVenta, $sucursal, array $context = [])
    {
        $companyId = $context['company_id'] ?? (Auth::check() ? Auth::user()->company_id : null);

        $posSettingQuery = PosSetting::query();
        if ($companyId !== null) {
            $posSettingQuery = PosSetting::withoutGlobalScope('company')->where('company_id', $companyId);
        }
        $posSetting = $posSettingQuery->latest()->first();

        if (!$posSetting) {
            return ['estado' => false, 'mensaje' => 'No se encontró configuración POS/SIAT para la empresa activa.'];
        }

        if (empty(Session::get('token_siat')) && method_exists($this, 'getToken')) {
            try {
                $this->getToken();
            } catch (\Throwable $e) {
                Log::warning('resolverContextoReversionAnulacion - No se pudo renovar token SIAT: ' . $e->getMessage());
            }
        }

        $bearer = 'Bearer ' . Session::get('token_siat');

        $puntoVentaQuery = SiatPuntoVenta::query();
        if ($companyId !== null) {
            $puntoVentaQuery = SiatPuntoVenta::withoutGlobalScope('company')->where('company_id', $companyId);
        }
        $puntoVenta = $puntoVentaQuery
            ->where('sucursal', (int) $sucursal)
            ->where('codigo_punto_venta', (int) $codigoPuntoVenta)
            ->first();

        if ($puntoVenta && method_exists($this, 'asegurarCufdVigente')) {
            try {
                $this->asegurarCufdVigente($puntoVenta);
            } catch (\Throwable $e) {
                Log::warning('resolverContextoReversionAnulacion - No se pudo asegurar CUFD vigente: ' . $e->getMessage());
            }
        }

        $cufdQuery = SiatCufd::query();
        if ($companyId !== null) {
            $cufdQuery = SiatCufd::withoutGlobalScope('company')->where('company_id', $companyId);
        }
        $cufdActivo = $cufdQuery
            ->where('sucursal', (int) $sucursal)
            ->where('codigo_punto_venta', (int) $codigoPuntoVenta)
            ->where('estado', true)
            ->orderBy('fecha_registro', 'desc')
            ->first();

        $factura = $context['factura_data'] ?? $this->getFacturaData((string) $cuf);

        $cuis = (is_array($factura) ? ($factura['cuis'] ?? $factura['codigoCuis'] ?? null) : null)
            ?? optional($puntoVenta)->codigo_cuis;
        $cufd = (is_array($factura) ? ($factura['cufd'] ?? $factura['codigoCufd'] ?? null) : null)
            ?? optional($cufdActivo)->codigo_cufd;
        $codigoControl = optional($cufdActivo)->codigo_control
            ?? (is_array($factura) ? ($factura['codigoControl'] ?? null) : null);

        return [
            'estado'        => true,
            'company_id'    => $companyId,
            'pos_setting'   => $posSetting,
            'bearer'        => $bearer,
            'factura'       => is_array($factura) ? $factura : null,
            'cuis'          => $cuis,
            'cufd'          => $cufd,
            'codigoControl' => $codigoControl,
        ];
    }

    /**
     * Busca el registro local anulado en customer_sales respetando el tenant activo.
     */
    public function buscarRegistroAnuladoParaReversion($cuf, $codigoDocumentoSector, $sucursal, $codigoPuntoVenta, $factura = null, array $context = [])
    {
        $companyId = $context['company_id'] ?? (Auth::check() ? Auth::user()->company_id : null);

        $baseQuery = function () use ($companyId) {
            if ($companyId !== null) {
                return CustomerSale::withoutGlobalScope('company')->where('company_id', $companyId);
            }
            return CustomerSale::query();
        };

        $registro = $baseQuery()
            ->where('cuf', (string) $cuf)
            ->orderBy('id', 'desc')
            ->first();

        if ($registro) {
            return $registro;
        }

        $nroFactura = (is_array($factura) ? ($factura['numeroFactura'] ?? null) : null)
            ?? ($context['factura_numero'] ?? null);
        $valorDocumento = (is_array($factura) ? ($factura['numeroDocumento'] ?? null) : null)
            ?? ($context['factura_nit'] ?? null);

        $query = $baseQuery()
            ->where('estado_factura', 'ANULADO')
            ->where('sucursal', (int) $sucursal)
            ->where('codigo_punto_venta', (int) $codigoPuntoVenta);

        if ($codigoDocumentoSector !== null && $codigoDocumentoSector !== '') {
            $query->where('codigo_documento_sector', (int) $codigoDocumentoSector);
        }

        if ($nroFactura !== null && trim((string) $nroFactura) !== '') {
            $nroStr = trim((string) $nroFactura);
            $query->where(function ($q) use ($nroStr) {
                $q->where('nro_factura', $nroStr)
                  ->orWhere('nro_factura_manual', $nroStr);
            });
        }

        if ($valorDocumento !== null && trim((string) $valorDocumento) !== '') {
            $query->where('valor_documento', trim((string) $valorDocumento));
        }

        return $query->orderBy('id', 'desc')->first();
    }

    /**
     * Ejecuta la llamada HTTP de reversión de anulación y actualiza el registro local en customer_sales.
     */
    protected function ejecutarReversionAnulacionSiat($endpointPath, array $body, $cuf, $codigoDocumentoSector, $sucursal, $codigoPuntoVenta, array $ctx, array $context = [])
    {
        $host = rtrim((string) $ctx['pos_setting']->url_operaciones, '/');
        $url = $host . $endpointPath;

        Log::info("revertirAnulacion - URL => " . $url);
        Log::info("revertirAnulacion - Body => " . json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            $response = Http::withHeaders([
                'Authorization' => $ctx['bearer'],
            ])->post($url, $body);

            $httpStatus = $response->status();
            Log::info("revertirAnulacion - HTTP Status => " . $httpStatus);
            Log::info("revertirAnulacion - Response => " . $response->body());
        } catch (\Exception $e) {
            Log::error("revertirAnulacion - ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return ['mensaje' => 'Error de conexión: ' . $e->getMessage(), 'estado' => false];
        }

        if ($response->successful()) {
            $dataResponse = $response->json();

            $registro = $this->buscarRegistroAnuladoParaReversion(
                $cuf,
                $codigoDocumentoSector,
                $sucursal,
                $codigoPuntoVenta,
                $ctx['factura'],
                $context
            );

            if (!$registro) {
                Log::warning("revertirAnulacion - SIAT OK pero sin registro local en customer_sales", [
                    'company_id' => $ctx['company_id'],
                    'cuf' => $cuf,
                    'sucursal' => $sucursal,
                    'punto_venta' => $codigoPuntoVenta,
                ]);
                return [
                    'estado'  => false,
                    'mensaje' => 'No existe registro local para revertir la anulación (no se creó ningún registro nuevo)',
                ];
            }

            $registro->estado_factura = 'VIGENTE';
            $registro->cuf = (string) $cuf;
            if (!empty($ctx['cufd'])) {
                $registro->codigo_cufd = $ctx['cufd'];
            }
            $registro->save();

            $nroMsj = $registro->nro_factura ?? $registro->nro_factura_manual ?? ($ctx['factura']['numeroFactura'] ?? 'N/A');
            $codigoEstado = $dataResponse['codigo_estado'] ?? $dataResponse['codigoEstado'] ?? 'OK';
            $codigoDesc = $dataResponse['codigo_descripcion'] ?? $dataResponse['codigoDescripcion'] ?? 'Reversión de anulación procesada correctamente';

            return [
                'estado'  => true,
                'mensaje' => 'Factura Nro. ' . $nroMsj . '\n Estado: ' . $codigoEstado . ' - ' . $codigoDesc,
            ];
        }

        $httpStatus = $response->status();
        $error = $response->json();
        $tituloError = $error['status'] ?? $httpStatus;

        if ($tituloError == 500) {
            $msj = 'Error interno del servidor.';
        } elseif ($tituloError == 400) {
            $msgItem = $error['mensajesRecepcion'][0] ?? null;
            if (is_array($msgItem)) {
                $msj = 'Código: ' . ($msgItem['codigo'] ?? 'N/A') . ' - ' . ($msgItem['descripcion'] ?? 'Error desconocido');
            } else {
                $msj = $error['title'] ?? 'Error en solicitud (400)';
            }
        } else {
            $msj = $error['title'] ?? ('Error al revertir la anulación (HTTP ' . $httpStatus . ')');
        }

        Log::error("revertirAnulacion - Error HTTP {$httpStatus}: {$msj}");
        return ['mensaje' => $msj, 'estado' => false];
    }

    public function revertirAnulacionFacturaGestionada($cuf, $motivoAnulacion, $codigoPuntoVenta, $sucursal, $context = [])
    {
        $ctx = $this->resolverContextoReversionAnulacion($cuf, $codigoPuntoVenta, $sucursal, $context);
        if (!$ctx['estado']) {
            return $ctx;
        }

        $body = [
            'codigoControl'    => $ctx['codigoControl'],
            'codigoPuntoVenta' => (int) $codigoPuntoVenta,
            'cuf'              => (string) $cuf,
            'cufd'             => $ctx['cufd'],
            'cuis'             => $ctx['cuis'],
            'nit'              => $ctx['pos_setting']->nit_emisor,
            'sucursal'         => (int) $sucursal,
        ];

        $codigoDocSector = $context['codigo_documento_sector']
            ?? (is_array($ctx['factura']) ? ($ctx['factura']['codigoDocumentoSector'] ?? null) : null);

        return $this->ejecutarReversionAnulacionSiat(
            '/factura.venta/revierte.anula.factura',
            $body,
            $cuf,
            $codigoDocSector,
            $sucursal,
            $codigoPuntoVenta,
            $ctx,
            $context
        );
    }

    public function revertirAnulacionNotaAjuste($cuf, $motivoAnulacion, $codigoPuntoVenta, $sucursal, $codigoDocumento = 24, $context = [])
    {
        $ctx = $this->resolverContextoReversionAnulacion($cuf, $codigoPuntoVenta, $sucursal, $context);
        if (!$ctx['estado']) {
            return $ctx;
        }

        $body = [
            'codigoDocumento'  => (int) $codigoDocumento,
            'codigoPuntoVenta' => (int) $codigoPuntoVenta,
            'cuf'              => (string) $cuf,
            'cufd'             => $ctx['cufd'],
            'cuis'             => $ctx['cuis'],
            'motivo'           => (int) ($motivoAnulacion ?: 1),
            'nit'              => $ctx['pos_setting']->nit_emisor,
            'sucursal'         => (int) $sucursal,
        ];

        return $this->ejecutarReversionAnulacionSiat(
            '/documento.ajuste/revertir.anula.nota.ajuste',
            $body,
            $cuf,
            $codigoDocumento,
            $sucursal,
            $codigoPuntoVenta,
            $ctx,
            $context
        );
    }

    /**
     * Consulta el estado vigente de una factura gestionada directamente en el servicio SIAT.
     */
    public function consultarEstadoFacturaGestionada($cuf, $codigoPuntoVenta, $sucursal, array $context = [])
    {
        $companyId = $context['company_id'] ?? (Auth::check() ? Auth::user()->company_id : null);

        $posSettingQuery = PosSetting::query();
        if ($companyId !== null) {
            $posSettingQuery = PosSetting::withoutGlobalScope('company')->where('company_id', $companyId);
        }
        $posSetting = $posSettingQuery->latest()->first();

        if (!$posSetting) {
            return [
                'estado'  => false,
                'mensaje' => 'No se encontró configuración POS/SIAT para la empresa activa.',
            ];
        }

        if (empty(Session::get('token_siat')) && method_exists($this, 'getToken')) {
            try {
                $this->getToken();
            } catch (\Throwable $e) {
                Log::warning('consultarEstadoFacturaGestionada - No se pudo renovar token SIAT: ' . $e->getMessage());
            }
        }

        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = rtrim((string) $posSetting->url_operaciones, '/');
        $endpoint = $context['endpoint'] ?? '/factura.venta/estado.factura.gestionada';
        $url = $host . $endpoint;

        $body = [
            'codigoPuntoVenta' => (int) $codigoPuntoVenta,
            'cuf'              => (string) $cuf,
            'nit'              => (int) $posSetting->nit_emisor,
            'sucursal'         => (int) $sucursal,
        ];

        Log::info('consultarEstadoFacturaGestionada - URL => ' . $url);
        Log::info('consultarEstadoFacturaGestionada - Body => ' . json_encode($body, JSON_UNESCAPED_UNICODE));

        try {
            $response = Http::timeout(25)->withHeaders([
                'Authorization' => $bearer,
            ])->post($url, $body);

            $httpStatus = $response->status();
            Log::info('consultarEstadoFacturaGestionada - HTTP Status => ' . $httpStatus);
            Log::info('consultarEstadoFacturaGestionada - Response => ' . $response->body());
        } catch (\Exception $e) {
            Log::error('consultarEstadoFacturaGestionada - Error de conexión: ' . $e->getMessage());
            return [
                'estado'  => false,
                'mensaje' => 'Error de conexión con el servicio SIAT: ' . $e->getMessage(),
            ];
        }

        $localRecordQuery = $companyId !== null
            ? CustomerSale::withoutGlobalScope('company')->where('company_id', $companyId)
            : CustomerSale::query();
        $localRecord = $localRecordQuery->where('cuf', (string) $cuf)->orderBy('id', 'desc')->first(['id', 'nro_factura', 'estado_factura', 'codigo_recepcion']);

        if ($response->successful()) {
            $data = $response->json();
            $codigoEstado = $data['codigo_estado'] ?? $data['codigoEstado'] ?? null;
            $codigoDesc = $data['codigo_descripcion'] ?? $data['codigoDescripcion'] ?? 'SIN DESCRIPCIÓN';
            $codigoRecepcion = $data['codigo_recepcion'] ?? $data['codigoRecepcion'] ?? null;
            $isTransaccion = (bool) ($data['istransaccion'] ?? $data['transaccion'] ?? false);
            $mensajes = $data['mensajes_recepcion'] ?? $data['mensajesRecepcion'] ?? [];

            $urlSiat = trim((string) ($context['url_qr'] ?? $data['ulr_qr'] ?? $data['url_qr'] ?? ''));
            if ($urlSiat === '') {
                try {
                    $facturaInfo = $this->getFacturaData((string) $cuf);
                    if (is_array($facturaInfo)) {
                        $urlSiat = trim((string) ($facturaInfo['ulr_qr'] ?? $facturaInfo['url_qr'] ?? ''));
                    }
                } catch (\Throwable $e) {}
            }

            return [
                'estado'             => true,
                'codigo_estado'      => $codigoEstado,
                'codigo_descripcion' => $codigoDesc,
                'codigo_recepcion'   => $codigoRecepcion,
                'istransaccion'      => $isTransaccion,
                'mensajes_recepcion' => is_array($mensajes) ? $mensajes : [],
                'estado_local'       => $localRecord ? $localRecord->estado_factura : null,
                'nro_factura_local'  => $localRecord ? $localRecord->nro_factura : null,
                'url_siat'           => $urlSiat !== '' ? $urlSiat : null,
                'mensaje'            => 'Estado SIAT: ' . ($codigoEstado ?? '-') . ' - ' . $codigoDesc,
            ];
        }

        $httpStatus = $response->status();
        $error = $response->json();
        $tituloError = $error['status'] ?? $httpStatus;

        if ($tituloError == 500) {
            $msj = 'Error interno del servidor SIAT (500).';
        } elseif ($tituloError == 400) {
            $msgItem = $error['mensajesRecepcion'][0] ?? $error['mensajes_recepcion'][0] ?? null;
            if (is_array($msgItem)) {
                $msj = 'Código: ' . ($msgItem['codigo'] ?? 'N/A') . ' - ' . ($msgItem['descripcion'] ?? 'Error desconocido');
            } else {
                $msj = $error['title'] ?? $error['mensaje'] ?? 'Error en solicitud al SIAT (400).';
            }
        } else {
            $msj = $error['title'] ?? ('Error al consultar estado de factura (HTTP ' . $httpStatus . ').');
        }

        return [
            'estado'  => false,
            'mensaje' => $msj,
        ];
    }

    /**
     * Consulta el estado de una Nota de Crédito-Débito (Documento de Ajuste) directamente en SIAT.
     */
    public function consultarEstadoNotaAjusteGestionada($cuf, $codigoPuntoVenta, $sucursal, array $context = [])
    {
        $context['endpoint'] = '/documento.ajuste/consulta.nota.ajuste.gestionada';
        return $this->consultarEstadoFacturaGestionada($cuf, $codigoPuntoVenta, $sucursal, $context);
    }
    // funcion para reenviar solo una venta facturada
    public function reenviarFactura($cuf, $correo, $telefono)
    {
        $pos_setting = PosSetting::latest()->first();
        $nit = $pos_setting->nit_emisor;
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/notification/whatsapp/generico';
        log::info("CUF: " . $cuf);
        log::info("NIT: " . $nit);
        $body = [
            'correo' => $correo,
            'cuf' => $cuf,
            'nit' => $nit,
            'telefono' => $telefono
        ];
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post(
            $host . $path,
            $body
        );
        log::info("URL => " . $host . $path);
        log::info("Body => " . json_encode($body));
        // procedemos a cambiar el estado de la factura de VIGENTE -> ANULADO
        log::info("Response => " . json_encode($response->json()));
        if ($response->successful()) {
            $msj = 'Respuesta Exitosa.';
            $data_response = $response->json();
            //$respuesta = array('mensaje' => $data_response['MENSAJE'], 'estado' => true);
            $respuesta = array('mensaje' => "Factura enviada correctamente!.", 'estado' => true);
        } else {
            $error = $response->json();
            log::warning(json_encode($error));
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $msj = 'Error interno del servidor.';
                $respuesta = array('mensaje' => $error['message'], 'estado' => false);
            } elseif ($titulo_error == 400) {
                //$data_response = $error['mensajesRecepcion'][0];
                $respuesta = array('mensaje' => $error['title'], 'estado' => false);
            }
            log::warning('Error! archivo SiatTrait, reenviarFactura => ');
            log::warning($error);
            //Session::flash('info', $msj);
        }
        return $respuesta;
    }


    // verificar si los servicios están caídos 
    public function verificarServiciosSiat()
    {
        $pos_setting = PosSetting::select('user_siat', 'pass_siat', 'url_siat', 'url_operaciones', 'nit_emisor')->latest()->first();
        $user_siat = $pos_setting->user_siat;
        $pass_siat = $pos_setting->pass_siat;
        $url_siat = $pos_setting->url_siat;

        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/comunicacion/?';
        $nit_emisor = 'nit=' . $pos_setting->nit_emisor;
        $query = $nit_emisor;
        log::info($host . $path . $query);
        if ($user_siat && $pass_siat && $url_siat) {
            try {
                $response = Http::timeout(3)->withHeaders([
                    'Authorization' => $bearer,
                ])->post($host . $path . $query);
            } catch (\Throwable $th) {
                log::warning(json_encode($th));
                $msj = 'Problemas de conexión Siat | Servidor';
                Session::flash('warning', $msj);
                return;
            }
            log::info(json_encode($response));
            //entre 200 y 299
            if ($response->successful()) {
                log::info($response->json());
                $estado_sin = $response->json();
                return $estado_sin['RESPUESTA'];
            }
        }
    }


    // funcion para resgistrar un evento significativo para un punto de venta
    public function registrarEventoSignificativo($id)
    {
        $control_contingencia_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/operaciones/registro.evento.significativo';

        $data_control = ControlContingencia::where('id', $control_contingencia_id)->first();
        $registro_cufd = SiatCufd::where('sucursal', $data_control->sucursal)->where('codigo_punto_venta', $data_control->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $fecha_actual = date('Y-m-d H:i:s');

        // body
        $body = [
            'codigoMotivoEvento' => $data_control->codigo_evento,
            'descripcion' => $data_control->descripcion,
            'cufdEvento' => $data_control->cufd_evento,
            'codigoPuntoVenta' => $data_control->codigo_punto_venta,
            'sucursal' => $data_control->sucursal,
            'cuis' => $data_control->cuis,
            'cufd' => $registro_cufd->codigo_cufd,
            'nit' => $pos_setting->nit_emisor,
            'fechaInicio' => $data_control->fecha_inicio_evento,
            'fechaFin' => $fecha_actual
        ];

        log::info($host . $path);
        log::info(json_encode($body));
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $body);

        // procedemos a guardar los datos
        $data_response = $response->json();
        $msj = '';
        if ($response->successful()) {

            // actualizamos Control Contingencia
            $data_control->fecha_fin_evento = $fecha_actual;
            $data_control->cufd_valido = $registro_cufd->codigo_cufd;
            $data_control->estado = 'EVENTO_REGISTRADO';
            $data_control->codigo_registro_evento = $data_response['CODIGO_RECEPCION'];
            $data_control->save();

            $msj = 'Evento Significativo fue registrado exitosamente. Recepción: ' . $data_response['CODIGO_RECEPCION'];
            log::info('SiatTrait@registrarEventoSignificativo - ' . $msj . ' - Control Contingencia id: ' . $control_contingencia_id);
            Session::flash('info', $msj);
        } else {
            log::warning('Error! archivo SiatTrait, operacion_registrarEventoSignificativo => ');
            log::warning(json_encode($response->json()));
            $mensajes = $data_response['mensajes'];
            foreach ($mensajes as $key => $mensaje) {
                $msj .= ' Error: ' . $mensaje['codigo'] . ' - ' . $mensaje['descripcion'] . '.';
            }
            Session::flash('info', $msj);
        }
    }


    public function envioPaqueteRecepcion($control_contingencia_paquete_id, $nro_factura_inicial, $nro_factura_final)
    {
        // http://66.94.100.10:5014/factura.venta/factura.paquete.recepcion?cafc=0&codigoControl=4D8ACC9DD5E6D74&codigoControlEvento=862438&codigoDocumento=1&codigoEventoSignificativo=1&codigoPuntoVenta=0&cufd=codigo-cufd&cufdEvento=cufd-evento&cuis=FD520714&nit=388615026&sucursal=0&tipoFacturaDocumento=1
        
        Log::info("ENVIO PAQUETE CONTINGENCIA - Paquete ID: " . $control_contingencia_paquete_id);
        
        $data_c_contingencia_paquete = ControlContingenciaPaquetes::where('id', $control_contingencia_paquete_id)->first();
        $control_contingencia_id = $data_c_contingencia_paquete->control_contingencia_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.paquete.recepcion?';
        
        $data_control = ControlContingencia::where('id', $control_contingencia_id)->first();
        $registro_cufd_anterior = SiatCufd::where('codigo_cufd', $data_control->cufd_evento)->first();
        $registro_cufd_valido = SiatCufd::where('codigo_cufd', $data_control->cufd_valido)->first();
        
        $codigo_cafc = "";
        if ($data_control->codigo_evento > 4) {
            $data_credencial_cafc = CredencialCafc::where('sucursal', $data_control->sucursal)
                ->where('codigo_punto_venta', $data_control->codigo_punto_venta)
                ->where('codigo_documento_sector', $data_control->codigo_documento_sector)
                ->where('is_active', true)
                ->first();

            $codigo_cafc = $data_credencial_cafc->codigo_cafc;
        }
        
        Log::info("Endpoint: " . $host . $path);

        // query
        $query = 'cafc=' . $codigo_cafc;
        $query .= '&cuis=' . $data_control->cuis;
        $query .= '&sucursal=' . $data_control->sucursal;
        $query .= '&codigoPuntoVenta=' . $data_control->codigo_punto_venta;
        $query .= '&nit=' . $pos_setting->nit_emisor;
        $query .= '&codigoDocumento=' . $data_control->codigo_documento_sector;

        $query .= '&codigoControl=' . $registro_cufd_valido->codigo_control;
        $query .= '&cufd=' . $registro_cufd_valido->codigo_cufd;

        $query .= '&tipoFacturaDocumento=' . 1;
        $query .= '&codigoEventoSignificativo=' . $data_control->codigo_registro_evento;

        $query .= '&codigoControlEvento=' . $registro_cufd_anterior->codigo_control;
        $query .= '&cufdEvento=' . $registro_cufd_anterior->codigo_cufd;

        $query .= '&factura_inicial=' . $nro_factura_inicial;
        $query .= '&factura_final=' . $nro_factura_final;

        Log::info("URL => " . $host . $path . $query);

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path . $query);
            
            $http_status = $response->status();
        } catch (\Exception $e) {
            Log::error("ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return 'Error: Problemas de conexión con SIAT';
        }

        $data_response = $response->json();
        
        $msj = '';
        if ($response->successful()) {
            Log::info("Response => " . json_encode($data_response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            
            // se procede a guardar y/o actualizar datos de la respuesta (response) del envío del paquete
            $data_c_contingencia_paquete->fecha_de_envio = Carbon::now();
            $data_c_contingencia_paquete->codigo_recepcion = $data_response['codigo_recepcion'];
            $data_c_contingencia_paquete->respuesta_servicio = $data_response['codigo_estado'];
            $data_c_contingencia_paquete->estado = $data_response['codigo_descripcion'];
            $data_c_contingencia_paquete->log_errores = $data_response['mensajes_recepcion'];
            $data_c_contingencia_paquete->save();

            return $data_response['codigo_descripcion'];
        } else {
            Log::error("HTTP Status: " . $response->status());
            Log::error("Response => " . json_encode($response->json(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return 'Error: Servicios caídos';
        }
    }

    // Función para recorrer una lista de ventas pertenecientes a un paquete, y crear archivo CSV
    public function crearArchivoPaquete($listas, $data_contingencia)
    {
        if ($data_contingencia->codigo_evento > 4) {
            // si evento es mayor a 4, se precisa el cafc, y el nro_factura es manual
            foreach ($listas as $key => $value) {
                foreach ($value as $venta) {
                    $todo_cadena[] = $this->obtenerArregloVentaCafc($venta);
                }
            }
        } else {
            foreach ($listas as $key => $value) {
                foreach ($value as $venta) {
                    $todo_cadena[] = $this->obtenerArregloVenta($venta);
                }
            }
        }

        // instancia 
        log::info('Iniciando creacion de archivo CSV de facturas...');
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        if ($data_contingencia->tipo_factura == 'compra-venta') {
            $textoEncabezado = $this->textoEncabezadoCSV_CompraVenta();
        }
        if ($data_contingencia->tipo_factura == 'alquiler') {
            $textoEncabezado = $this->textoEncabezadoCSV_Alquiler();
        }
        if ($data_contingencia->tipo_factura == 'servicio-basico') {
            $textoEncabezado = $this->textoEncabezadoCSV_Servicios();
        }
        $sheet->fromArray($textoEncabezado);
        $data_row[] = "";
        $contador_fila = 2;
        foreach ($todo_cadena as $contenido) {
            foreach ($contenido as $row) {
                $sheet->fromArray($row, null, 'A' . $contador_fila);
                // para ambito de pruebas
                //$data_row[$contador_fila] = array_combine($textoEncabezado, $row);
                $contador_fila++;
            }
        }

        //log::info('El archivo CSV tiene las siguiente información: ');
        //log::info($data_row);
        // como se desea guardar
        $writer = new Csv($spreadsheet);
        $writer->setUseBOM(true);
        $writer->setDelimiter('|');
        $writer->setEnclosureRequired(false);

        $writer->save("export.csv");
        log::info('Se Genero el Archivo CSV de facturas');


        return $todo_cadena;
    }

    // Se crear un arreglo de todas las especificaciones de la respectiva venta
    public function obtenerArregloVenta($id)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();

        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }



        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_unit = Unit::where('id', $info_product->unit_id)->first();
            if ($info_product->unit_id > 0) {
                $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
            } else {
                $info_par_unit['codigo_clasificador'] = "58";
                $info_par_unit['descripcion'] = "UNIDAD (SERVICIOS)";
            }
            if ($data_cliente->codigo_documento_sector == 2) {
                // Alquiler
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->created_at,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->customer_id,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2),
                    number_format($data_gift_card->amount, 2),
                    number_format($data_venta->order_discount, 2),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    $data_cliente->codigo_documento_sector,
                    $data_cliente->glosa_periodo_facturado,

                    // Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2),
                    number_format($product_sales->discount, 2),
                    number_format($product_sales->total, 2),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 1) {
                // CompraVenta
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->created_at,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->customer_id,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2),
                    number_format($data_gift_card->amount, 2),
                    number_format($data_venta->order_discount, 2),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    1,


                    //Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2),
                    number_format($product_sales->discount, 2),
                    number_format($product_sales->total, 2),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 13) {
                // FACTURA SERVICIOS
                $data_o[$nro_prod_sales] = [
                    '' . ($pos_setting->nit_emisor),
                    '' . $pos_setting->razon_social_emisor,
                    '' . $data_sucursal->ciudad_municipio,
                    '' . $data_sucursal->telefono,

                    '' . $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    '' . $data_cliente->sucursal,
                    '' . $data_siat_cufd->direccion,
                    '' . $data_cliente->codigo_punto_venta,
                    '' . $data_cliente->created_at,

                    '' . $data_cliente->razon_social,
                    '' . $data_cliente->tipo_documento,
                    '' . $data_cliente->valor_documento,
                    '' . $complemento,
                    '' . $data_cliente->codigofijo,
                    '' . $data_cliente->email,

                    '' . $data_cliente->tipo_metodo_pago,
                    '' . $nro_tarjeta,
                    '' . number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva), 2),
                    '' . number_format(($data_venta->grand_total - $data_gift_card->amount + $data_cliente->ajuste_sujeto_iva), 2),
                    1,
                    1,
                    '' . number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva), 2),

                    '' . number_format($data_venta->order_discount, 2),
                    '' . $data_cliente->codigo_excepcion,
                    // cafc
                    '',
                    '' . $data_leyenda->descripcion_leyenda,
                    '' . $user = $data_cliente->usuario,
                    '' . $data_cliente->codigo_documento_sector,

                    '' . $data_cliente->mes,
                    '' . $data_cliente->gestion,
                    '' . $data_cliente->ciudad,
                    '' . $data_cliente->zona,
                    '' . $data_cliente->categoria,
                    '' . $data_cliente->numero_medidor,
                    '' . $data_cliente->lectura_medidor_anterior,
                    '' . $data_cliente->lectura_medidor_actual,
                    '' . $data_cliente->domicilio_cliente,
                    '' . $data_cliente->consumo_periodo,

                    '' . $data_cliente->beneficiario_ley_1886,
                    '' . $data_cliente->monto_descuento_ley_1886,
                    '' . $data_cliente->monto_descuento_tarifa_dignidad,

                    '' . $data_cliente->tasa_aseo,
                    '' . $data_cliente->tasa_alumbrado,
                    '' . $data_cliente->otras_tasas,

                    '' . $data_cliente->ajuste_no_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_no_sujeto_iva,

                    '' . $data_cliente->ajuste_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_sujeto_iva,

                    '' . $data_cliente->otros_pagos_no_sujeto_iva,
                    '' . $data_cliente->detalle_otros_pagos_no_sujeto_iva,

                    // Detalle producto
                    '' . $info_product->codigo_actividad,
                    '' . $info_product->codigo_producto_servicio,
                    '' . $info_product->code,
                    '' . $info_product->name,
                    '' . $product_sales->qty,
                    '' . $info_par_unit['codigo_clasificador'],
                    '' . number_format($product_sales->net_unit_price, 2),
                    '' . number_format($product_sales->discount, 2),
                    '' . number_format($product_sales->total, 2),
                    '' . $info_par_unit['descripcion'],
                ];
            }
        }

        return $data_o;
    }

    // Arreglo de ventas con evento significativos con cafc
    public function obtenerArregloVentaCafc($id)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();

        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }



        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_unit = Unit::where('id', $info_product->unit_id)->first();
            if ($info_product->unit_id > 0) {
                $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
            } else {
                $info_par_unit['codigo_clasificador'] = "58";
                $info_par_unit['descripcion'] = "UNIDAD (SERVICIOS)";
            }
            if ($data_cliente->codigo_documento_sector == 2) {
                // Alquiler
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura_manual,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->fecha_manual,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->customer_id,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2),
                    number_format($data_gift_card->amount, 2),
                    number_format($data_venta->order_discount, 2),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    $data_cliente->codigo_documento_sector,
                    $data_cliente->glosa_periodo_facturado,

                    // Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2),
                    number_format($product_sales->discount, 2),
                    number_format($product_sales->total, 2),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 1) {
                // CompraVenta
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura_manual,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->fecha_manual,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->customer_id,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2),
                    number_format($data_gift_card->amount, 2),
                    number_format($data_venta->order_discount, 2),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    1,


                    //Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2),
                    number_format($product_sales->discount, 2),
                    number_format($product_sales->total, 2),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 13) {
                // FACTURA SERVICIOS
                $data_o[$nro_prod_sales] = [
                    '' . ($pos_setting->nit_emisor),
                    '' . $pos_setting->razon_social_emisor,
                    '' . $data_sucursal->ciudad_municipio,
                    '' . $data_sucursal->telefono,

                    '' . $data_cliente->nro_factura_manual,
                    // cuf
                    '',
                    // cufd
                    '',
                    '' . $data_cliente->sucursal,
                    '' . $data_siat_cufd->direccion,
                    '' . $data_cliente->codigo_punto_venta,
                    '' . $data_cliente->fecha_manual,

                    '' . $data_cliente->razon_social,
                    '' . $data_cliente->tipo_documento,
                    '' . $data_cliente->valor_documento,
                    '' . $complemento,
                    '' . $data_cliente->customer_id,
                    '' . $data_cliente->email,

                    '' . $data_cliente->tipo_metodo_pago,
                    '' . $nro_tarjeta,
                    '' . number_format($data_venta->grand_total, 2),
                    '' . number_format(($data_venta->grand_total - $data_gift_card->amount), 2),
                    1,
                    1,
                    '' . number_format($data_venta->grand_total, 2),

                    '' . number_format($data_venta->order_discount, 2),
                    '' . $data_cliente->codigo_excepcion,
                    // cafc
                    '',
                    '' . $data_leyenda->descripcion_leyenda,
                    '' . $user = $data_cliente->usuario,
                    '' . $data_cliente->codigo_documento_sector,

                    '' . $data_cliente->mes,
                    '' . $data_cliente->gestion,
                    '' . $data_cliente->ciudad,
                    '' . $data_cliente->zona,
                    '' . $data_cliente->categoria,
                    '' . $data_cliente->numero_medidor,
                    '' . $data_cliente->lectura_medidor_anterior,
                    '' . $data_cliente->lectura_medidor_actual,
                    '' . $data_cliente->domicilio_cliente,
                    '' . $data_cliente->consumo_periodo,

                    '' . $data_cliente->beneficiario_ley_1886,
                    '' . $data_cliente->monto_descuento_ley_1886,
                    '' . $data_cliente->monto_descuento_tarifa_dignidad,

                    '' . $data_cliente->tasa_aseo,
                    '' . $data_cliente->tasa_alumbrado,
                    '' . $data_cliente->otras_tasas,

                    '' . $data_cliente->ajuste_no_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_no_sujeto_iva,

                    '' . $data_cliente->ajuste_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_sujeto_iva,

                    '' . $data_cliente->otros_pagos_no_sujeto_iva,
                    '' . $data_cliente->detalle_otros_pagos_no_sujeto_iva,

                    // Detalle producto
                    '' . $info_product->codigo_actividad,
                    '' . $info_product->codigo_producto_servicio,
                    '' . $info_product->code,
                    '' . $info_product->name,
                    '' . $product_sales->qty,
                    '' . $info_par_unit['codigo_clasificador'],
                    '' . number_format($product_sales->net_unit_price, 2),
                    '' . number_format($product_sales->discount, 2),
                    '' . number_format($product_sales->total, 2),
                    '' . $info_par_unit['descripcion'],
                ];
            }
        }

        return $data_o;
    }

    // texto cabecera de archivo csv
    public function textoEncabezadoCSV_CompraVenta()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "numeroSerie",
            "numeroImei",
            "nombreUnidadMedida"
        ];
    }

    // texto cabecera de archivo csv
    public function textoEncabezadoCSV_Alquiler()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            "periodoFacturado",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "numeroSerie",
            "numeroImei",
            "nombreUnidadMedida"
        ];
    }

    private function textoEncabezadoCSV_Servicios()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            // "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            // "glosa_periodo_facturado",
            "mes",
            "gestion",
            "ciudad",
            "zona",
            "categoria",
            "numeroMedidor",
            "lecturaMedidorAnterior",
            "lecturaMedidorActual",
            "domicilioCliente",
            "consumoPeriodo",
            "beneficiarioLey1886",
            "montoDescuentoLey1886",
            "montoDescuentoTarifaDignidad",
            "tasaAseo",
            "tasaAlumbrado",
            "otrasTasas",
            "ajusteNoSujetoIva",
            "DetalleAjusteNoSujetoIva",
            "AjusteSujetoIva",
            "DetalleAjusteSujetoIva",
            "OtrosPagosNoSujetoIva",
            "DetalleOtrosPagosNoSujetoIva",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "nombreUnidad"
        ];
    }

    // funcion para verificar el estado del envío de un paquete específico
    public function verificarEstadoPaquete($control_contingencia_paquete_id)
    {
        $data_c_contingencia_paquete = ControlContingenciaPaquetes::where('id', $control_contingencia_paquete_id)->first();
        $control_contingencia_id = $data_c_contingencia_paquete->control_contingencia_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.paquete.validacion';

        $data_control = ControlContingencia::where('id', $control_contingencia_id)->first();
        $registro_cufd_valido = SiatCufd::where('estado', true)->where('codigo_punto_venta', $data_control->codigo_punto_venta)->where('sucursal', $data_control->sucursal)->orderBy('fecha_registro', 'desc')->first();

        // query o body
        $query = [
            'codigoDocumento' => $data_control->codigo_documento_sector,
            'tipoFacturaDocumento' => "1",

            'nit' => $pos_setting->nit_emisor,
            'codigoRecepcion' => $data_c_contingencia_paquete->codigo_recepcion,
            'codigoControl' => $registro_cufd_valido->codigo_control,
            'cufd' => $registro_cufd_valido->codigo_cufd,

            'cuis' => $data_control->cuis,
            'sucursal' => $data_control->sucursal,
            'codigoPuntoVenta' => $data_control->codigo_punto_venta,
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        log::info($host . $path, $query);
        return $response;
    }

    public function getImprimirFactura($venta_id, $id = null)
    {
        if ($venta_id == null) {
            $data_cliente = CustomerSale::find($id);
        } else {
            $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();
        }
        $tipo_impresion = "rollo";

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/imprimir?';

        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $cuf = 'cuf=' . $data_cliente->cuf;
        $formato = '&formato=' . $tipo_impresion;
        $query = $cuf . $formato;

        log::info($host . $path . $query);
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);

        $respuesta = $response->json();
        if ($response->successful()) {
            log::info("Impresión de la factura con CUF=" . $data_cliente->cuf . ", RESPUESTA: " . $respuesta['ESTADO']);
        }
        if ($response->serverError()) {
            log::info("Error en impresión de la factura, response => " . json_encode($respuesta));
        }
        return $response->json();
    }

    public function getImprimirFacturaCuf($cuf)
    {
        $tipo_impresion = "rollo";
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/imprimir?';

        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);


        $cuf = 'cuf=' . $cuf;
        $formato = '&formato=' . $tipo_impresion;
        $query = $cuf . $formato;
        log::info($host . $path . $query);

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);

        $respuesta = $response->json();
        $result = [];
        if ($response->successful()) {
            log::info("Impresión de la factura con CUF=" . $cuf . ", RESPUESTA: " . $respuesta['ESTADO']);
            $result = $response->json();
        }
        if ($response->serverError()) {
            log::info("Error en impresión de la factura, response => " . json_encode($respuesta));
            $result = array("error" => $respuesta, "ESTADO" => "NOK");
        }
        return $result;
    }


    public function generarFacturaIndividualAlquiler($id)
    {

        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual';

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }

            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $product_sales->qty,
                "codigoProducto" => $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($product_sales->net_unit_price, 2, '.', ''),
                "subTotal" => number_format($product_sales->total, 2, '.', ''),
                "unidadMedida" => $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }
        // Construir data_body base - Alquiler
        $data_body = [
            'codigoControl' => $data_siat_cufd->codigo_control,
            'codigoDocumento' => $data_cliente->codigo_documento_sector,
            'codigoPuntoVenta' => $data_siat_cufd->codigo_punto_venta,
            'cuis' => $data_p_venta->codigo_cuis,
            'cuis' => $data_p_venta->codigo_cuis,
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $data_siat_cufd->sucursal,
            'formatoFactura' => $tipo_impresion,
            'adicionales' => $listAdicionales,
            'factura' => [
                'nitEmisor' => $pos_setting->nit_emisor,
                'razonSocialEmisor' => $pos_setting->razon_social_emisor,
                'direccion' => $data_siat_cufd->direccion,
                'fechaEmision' => "",
                'leyenda' => $data_leyenda->descripcion_leyenda,
                'montoGiftCard' => number_format($data_gift_card->amount, 2, '.', ''),
                'montoTotal' => number_format($data_venta->grand_total, 2, '.', ''),
                'montoTotalMoneda' => number_format($data_venta->grand_total, 2, '.', ''),
                'montoTotalSujetoIva' => number_format(($data_venta->grand_total - $data_gift_card->amount), 2, '.', ''),
                "codigoMetodoPago" => $data_cliente->tipo_metodo_pago,
                "municipio" => $data_sucursal->ciudad_municipio,

                "nombreRazonSocial" => $data_cliente->razon_social,
                "numeroDocumento" => $data_cliente->valor_documento,
                "numeroFactura" => $data_cliente->nro_factura,
                "numeroTarjeta" => $nro_tarjeta,
                "telefono" => $data_sucursal->telefono,
                "tipoCambio" => 1,
                "usuario" => $data_cliente->usuario,
                "cafc" => "",
                "codigoCliente" => $data_cliente->customer_id,
                "email" => $data_cliente->email,

                "periodoFacturado" => $data_cliente->glosa_periodo_facturado,
                "codigoDocumentoSector" => $data_cliente->codigo_documento_sector,
                "codigoExcepcion" => $data_cliente->codigo_excepcion,
                "codigoMoneda" => 1,
                "codigoPuntoVenta" => $data_siat_cufd->codigo_punto_venta,
                "codigoSucursal" => $data_siat_cufd->sucursal,
                "codigoTipoDocumentoIdentidad" => max(1, (int) $data_cliente->tipo_documento),
                "complemento" => $complemento,
                "cuf" => "",
                "cufd" => "",
                "descuentoAdicional" => number_format($data_venta->order_discount, 2, '.', ''),
                "detalle" => $data_product_sales,
            ]
        ];
        
        // Solo enviar CUFD cuando NO esté en modo centralizado - Alquiler
        if (($pos_setting->cufd_centralizado ?? 0) == 0) {
            $data_body['cufd'] = $data_siat_cufd->codigo_cufd;
            log::info('CUFD incluido en request (modo estándar) - Alquiler');
        } else {
            log::info('CUFD NO incluido en request (modo centralizado - flag activa) - Alquiler');
        }

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $data_body);
        log::info("URL => " . $host . $path, $data_body);
        log::info("Body => " . json_encode($data_body));

        $respuesta = array();

        if ($response->successful()) {

            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            $data_json = $response->json();
            $update_customer_sale->codigo_recepcion = $data_json['codigo_recepcion'];
            $update_customer_sale->cuf = $data_json['cuf'];
            $update_customer_sale->codigo_cufd = $data_siat_cufd->codigo_cufd;
            $update_customer_sale->xml = $data_json['xmlfactura'];
            $update_customer_sale->estado_factura = "VIGENTE";
            $update_customer_sale->save();

            $msj = "Venta Facturada correctamente";
            $respuesta = array('mensaje' => $msj, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'];
                log::warning("mensajes de Error => " . json_encode($mensajes_error));
                $descripcion = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    log::info($descripcion);
                }
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, generarFacturaIndividualAlquiler => ');
            log::warning($error);
        }
        return $respuesta;
    }


    public function generarFacturaServicioBasico($id)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.individual';

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $tipo_impresion = 'rollo';
        $nro_impresion = $pos_setting->type_print;
        $tipo_impresion = $this->formatoImpresion($nro_impresion);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();
        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_par_unit = null;

            if ($info_product && $info_product->unit_id > 0) {
                $info_unit = Unit::where('id', $info_product->unit_id)->first();
                if ($info_unit) {
                    $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
                }
            } else {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if (!$info_par_unit) {
                $info_par_unit = [
                    'codigo_clasificador' => "58",
                    'descripcion' => "UNIDAD (SERVICIOS)",
                ];
            }

            if ($data_cliente->codigo_documento_sector == 13) {
                $info_product->price = $info_product->price - $data_cliente->monto_descuento_ley_1886 - $data_cliente->monto_descuento_tarifa_dignidad;
            }

            $descripcion_adicional = "";
            if ($product_sales->description != null) {
                $descripcion_adicional = ' - ' . $product_sales->description;
            }

            $data_product_sales[$nro_prod_sales] = array(
                "actividadEconomica" => $info_product->codigo_actividad ? (string) $info_product->codigo_actividad : "620100",
                "cantidad" => $product_sales->qty,
                "codigoProducto" => $info_product->code,
                "codigoProductoSin" => $info_product->codigo_producto_servicio ? (int) $info_product->codigo_producto_servicio : 83141,
                "descripcion" => $info_product->name . $descripcion_adicional,
                "montoDescuento" => number_format($product_sales->discount, 2, '.', ''),
                "numeroImei" => "",
                "numeroSerie" => "",
                "precioUnitario" => number_format($product_sales->net_unit_price, 2, '.', ''),
                "subTotal" => number_format($product_sales->total, 2, '.', ''),
                "unidadMedida" => $info_par_unit['codigo_clasificador'],
                "nombreUnidadMedida" => $info_par_unit['descripcion'],
            );
        }
        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }
        if ($data_cliente->beneficiario_ley_1886 == null) {
            $data_cliente->beneficiario_ley_1886 = 0;
        }
        $listAdicionales = null;
        if (!empty($data_venta->sale_note)) {
            $listAdicionales[] = [
                "etiqueta" => "paciente",
                "valor"    => $data_venta->sale_note
            ];
        }

        $periodoFacturado = trim((string) ($data_cliente->glosa_periodo_facturado ?? ''));
        if ($periodoFacturado === '' && !empty($data_cliente->mes) && !empty($data_cliente->gestion)) {
            $periodoFacturado = trim((string) $data_cliente->mes) . '/' . trim((string) $data_cliente->gestion);
        }

        // Construir data_body base
        $data_body = [
            'codigoControl' => $data_siat_cufd->codigo_control,
            'codigoDocumento' => $data_cliente->codigo_documento_sector,
            'codigoPuntoVenta' => $data_siat_cufd->codigo_punto_venta,
            'cuis' => $data_p_venta->codigo_cuis,
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $data_siat_cufd->sucursal,
            'formatoFactura' => $tipo_impresion,
            'adicionales' => $listAdicionales,
            'factura' => [
                'nitEmisor' => $pos_setting->nit_emisor,
                'razonSocialEmisor' => $pos_setting->razon_social_emisor,
                'direccion' => $data_siat_cufd->direccion,
                'fechaEmision' => "",
                'leyenda' => $data_leyenda->descripcion_leyenda,
                'montoGiftCard' => number_format($data_gift_card->amount, 2, '.', ''),
                'montoTotal' => number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva), 2, '.', ''),
                'montoTotalMoneda' => number_format(($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva), 2, '.', ''),
                'montoTotalSujetoIva' => number_format(($data_venta->grand_total - $data_gift_card->amount + $data_cliente->ajuste_sujeto_iva), 2, '.', ''),
                "codigoMetodoPago" => $data_cliente->tipo_metodo_pago,
                "municipio" => $data_sucursal->ciudad_municipio,
                "nombreRazonSocial" => $data_cliente->razon_social,
                "numeroDocumento" => $data_cliente->valor_documento,
                "numeroFactura" => $data_cliente->nro_factura,
                "numeroTarjeta" => $nro_tarjeta,
                "telefono" => $data_sucursal->telefono,
                "tipoCambio" => 1,
                "usuario" => $data_cliente->usuario,
                "cafc" => "",
                "codigoCliente" => $data_cliente->codigofijo,
                "email" => $data_cliente->email,
                "periodoFacturado" => $periodoFacturado !== '' ? $periodoFacturado : null,
                "codigoDocumentoSector" => $data_cliente->codigo_documento_sector,
                "codigoExcepcion" => $data_cliente->codigo_excepcion,
                "codigoMoneda" => 1,
                "codigoPuntoVenta" => $data_siat_cufd->codigo_punto_venta,
                "codigoSucursal" => $data_siat_cufd->sucursal,
                "codigoTipoDocumentoIdentidad" => max(1, (int) $data_cliente->tipo_documento),
                "complemento" => $complemento,
                "cuf" => "",
                "cufd" => "",
                "descuentoAdicional" => number_format($data_venta->order_discount, 2, '.', ''),

                "mes" => $data_cliente->mes,
                "gestion" => $data_cliente->gestion,
                "ciudad" => $data_cliente->ciudad,
                "zona" => $data_cliente->zona,
                "categoria" => $data_cliente->categoria,
                "numeroMedidor" => $data_cliente->numero_medidor,
                "lecturaMedidorAnterior" => $data_cliente->lectura_medidor_anterior,
                "lecturaMedidorActual" => $data_cliente->lectura_medidor_actual,
                "domicilioCliente" => $data_cliente->domicilio_cliente,
                "consumoPeriodo" => $data_cliente->consumo_periodo,
                "beneficiarioLey1886" => $data_cliente->beneficiario_ley_1886,
                "montoDescuentoLey1886" => 0 + $data_cliente->monto_descuento_ley_1886,
                "montoDescuentoTarifaDignidad" => 0 + $data_cliente->monto_descuento_tarifa_dignidad,
                "tasaAseo" => $data_cliente->tasa_aseo,
                "tasaAlumbrado" => $data_cliente->tasa_alumbrado,
                "otrasTasas" => $data_cliente->otras_tasas,
                "ajusteNoSujetoIva" => $data_cliente->ajuste_no_sujeto_iva,
                "detalleAjusteNoSujetoIva" => $data_cliente->detalle_ajuste_no_sujeto_iva,
                "ajusteSujetoIva" => $data_cliente->ajuste_sujeto_iva,
                "detalleAjusteSujetoIva" => $data_cliente->detalle_ajuste_sujeto_iva,
                "otrosPagosNoSujetoIva" => 0 + $data_cliente->otros_pagos_no_sujeto_iva,
                "detalleOtrosPagosNoSujetoIva" => $data_cliente->detalle_otros_pagos_no_sujeto_iva,

                "detalle" => $data_product_sales,
            ]
        ];
        
        // Solo enviar CUFD cuando NO esté en modo centralizado - Servicio Básico
        if (($pos_setting->cufd_centralizado ?? 0) == 0) {
            $data_body['cufd'] = $data_siat_cufd->codigo_cufd;
            log::info('CUFD incluido en request (modo estándar) - Servicio Básico');
        } else {
            log::info('CUFD NO incluido en request (modo centralizado - flag activa) - Servicio Básico');
        }
        
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $data_body);
        log::info("URL => " . $host . $path);
        log::info("Body => " . json_encode($data_body));

        $respuesta = array();
        if ($response->successful()) {

            $update_customer_sale = CustomerSale::where('sale_id', $data_cliente->sale_id)->first();
            $data_json = $response->json();
            $update_customer_sale->codigo_recepcion = $data_json['codigo_recepcion'];
            $update_customer_sale->cuf = $data_json['cuf'];
            $update_customer_sale->codigo_cufd = $data_siat_cufd->codigo_cufd;
            $update_customer_sale->xml = $data_json['xmlfactura'];
            $update_customer_sale->estado_factura = "VIGENTE";
            $update_customer_sale->save();
            $totalGrand = ($data_venta->grand_total + $data_cliente->tasa_aseo + $data_cliente->tasa_alumbrado + $data_cliente->otras_tasas + $data_cliente->ajuste_sujeto_iva + $data_cliente->otros_pagos_no_sujeto_iva);
            $data_venta->total_price = $totalGrand;
            $data_venta->grand_total = $totalGrand;
            $data_venta->paid_amount = $totalGrand;
            $data_venta->save();
            $msj = "Venta Facturada correctamente";
            $respuesta = array('mensaje' => $msj, 'status' => true);
        } else {
            $error = $response->json();
            log::warning($error);
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['mensajesRecepcion'];
                $descripcion = "";
                foreach ($mensajes_error as $mensaje) {
                    $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    log::info($descripcion);
                }
                $msj = 'Problemas de conexión Siat, la venta no ha sido facturada. Error: ' . $titulo_error . $descripcion;
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, generarFacturaIndividualServicioBasico => ');
            log::warning($error);
        }
        return $respuesta;
    }

    // Crea archivo CSV para Factura Masiva
    public function crearArchivoCsvFacturaMasiva($listas, $data_factura_masiva)
    {
        log::info('Se esta creando data para el csv...');
        // optimizar tiempo de ejecucion en este proceso
        foreach ($listas as $key => $value) {
            foreach ($value as $venta) {
                $todo_cadena[] = $this->obtenerArregloFacturaMasiva($venta);
            }
        }
        // instancia 
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        if ($data_factura_masiva->codigo_documento_sector == '13') {
            $textoEncabezado = $this->textoEncabezadoFacturaMasivaCSV_servicios();
        }
        if ($data_factura_masiva->codigo_documento_sector == '1') {
            $textoEncabezado = $this->textoEncabezadoFacturaMasivaCSV_compraVenta();
        }
        if ($data_factura_masiva->codigo_documento_sector == '2') {
            $textoEncabezado = $this->textoEncabezadoFacturaMasivaCSV_alquiler();
        }

        $sheet->fromArray($textoEncabezado);

        $data_row[] = "";
        $contador_fila = 2;
        foreach ($todo_cadena as $contenido) {
            foreach ($contenido as $row) {
                $sheet->fromArray($row, null, 'A' . $contador_fila);
                // Para ámbito de pruebas
                //$data_row[$contador_fila] = array_combine($textoEncabezado, $row);
                $contador_fila++;
            }
        }
        log::info('Se esta creando el archivo csv...');
        //log::info('El archivo CSV tiene las siguiente información: ');
        //log::info($data_row);
        // como se desea guardar
        $writer = new Csv($spreadsheet);
        $writer->setUseBOM(true);
        $writer->setDelimiter('|');
        $writer->setEnclosureRequired(false);
        $namefile = "export_factura_masiva_" . date('dmY') . "_" . date('His') . ".csv";
        $writer->save("export_factura_masiva.csv");
        //$writer->save($namefile);
        //log::info('Se genero el archivo CSV '.$namefile);
        log::info('Se genero el archivo CSV');

        return $todo_cadena;
    }

    // Endpoint para Factura Masiva
    private function facturaMasivaRecepcion($factura_masiva_paquete_id)
    {
        // {{urlSiat}}/factura.venta/factura.masiva.recepcion?nit=388615026&codigoDocumentoSector=1&sucursal=0&codigoPuntoVenta=0&codigoControl={{codigo_control}}&tipoFacturaDocumento=1&cuis={{cuis}}&cufd={{cufd}}
        $data_f_masiva_paquete = FacturaMasivaPaquetes::where('id', $factura_masiva_paquete_id)->first();
        $factura_masiva_id = $data_f_masiva_paquete->factura_masiva_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.masiva.recepcion?';

        $data_control = FacturaMasiva::where('id', $factura_masiva_id)->first();
        $registro_cufd = SiatCufd::where('sucursal', $data_control->sucursal)->where('codigo_punto_venta', $data_control->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();

        // query
        $query = 'nit=' . $pos_setting->nit_emisor;
        $query .= '&codigoDocumentoSector=' . $data_control->codigo_documento_sector;
        $query .= '&sucursal=' . $data_control->sucursal;
        $query .= '&codigoPuntoVenta=' . $data_control->codigo_punto_venta;
        $query .= '&codigoControl=' . $registro_cufd->codigo_control;
        $query .= '&tipoFacturaDocumento=' . 1;
        $query .= '&cuis=' . $data_control->cuis;
        $query .= '&cufd=' . $registro_cufd->codigo_cufd;

        log::info($host . $path . $query);
        $response = Http::attach(
            'file',
            file_get_contents('export_factura_masiva.csv'),
            'export_factura_masiva.csv'
        )->withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path . $query);

        $data_response = $response->json();
        if ($response->successful()) {
            log::info("Respuesta FacturaMasivaR: " . json_encode($data_response));
            // se procede a guardar y/o actualizar datos de la respuesta (response) del envío del paquete
            $data_f_masiva_paquete->fecha_de_envio = Carbon::now();
            $data_f_masiva_paquete->codigo_recepcion = $data_response['codigo_recepcion'];
            $data_f_masiva_paquete->respuesta_servicio = $data_response['codigo_estado'];
            $data_f_masiva_paquete->estado = $data_response['codigo_descripcion'];
            $data_f_masiva_paquete->log_errores = $data_response['mensajes_recepcion'];
            $data_f_masiva_paquete->save();

            return $data_response['codigo_descripcion'];
        } else {
            log::warning('Error! archivo SiatTrait, facturaMasivaRecepcion => ');
            log::warning($response->json());
            return 'Error: Servicios caídos';
        }
    }

    private function obtenerArregloFacturaMasiva($id)
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first();

        $data_venta = Sale::where('id', $venta_id)->first();
        $data_biller = Biller::where('id', $data_venta->biller_id)->first();
        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $data_biller->sucursal,
            'codigo_punto_venta' => $data_biller->punto_venta_siat
        ])->first();
        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)->where('estado', true)->orderBy('fecha_registro', 'desc')->first();
        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first();

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $data_gift_card = new Payment();
        // obteniendo los productos vendidos
        // y guardalos en un array
        $array_product_sales = DB::table('product_sales')->where('sale_id', '=', $venta_id)->get();

        $array_payment_sales = DB::table('payments')->where('sale_id', '=', $venta_id)->get();
        $nro_de_pagos = $array_payment_sales->count();
        foreach ($array_payment_sales as $item_pago) {
            if ($item_pago->paying_method == "Tarjeta_Regalo") {
                $data_gift_card = $item_pago;
            }
        }

        // preguntar casos de NULL, setear valor 0;
        if ($data_gift_card->amount == null) {
            $data_gift_card->amount = 0;
        }
        if ($data_venta->order_discount == null) {
            $data_venta->order_discount = 0;
        }
        $nro_tarjeta = null;
        if (!empty($data_cliente->numero_tarjeta_credito_debito)) {
            $cardDigits = preg_replace('/\D/', '', (string) $data_cliente->numero_tarjeta_credito_debito);
            $len = strlen($cardDigits);
            if ($len >= 13 && $len <= 16) {
                $nro_tarjeta = substr($cardDigits, 0, 4) . str_repeat('0', $len - 8) . substr($cardDigits, -4);
            } elseif ($len > 0) {
                $nro_tarjeta = $cardDigits;
            }
        }
        $complemento = "";
        if ($data_cliente->complemento_documento != null) {
            $complemento = $data_cliente->complemento_documento;
        }

        foreach ($array_product_sales as $nro_prod_sales => $product_sales) {
            $info_product = Product::where('id', $product_sales->product_id)->first();
            $info_unit = Unit::where('id', $info_product->unit_id)->first();
            if ($info_product->unit_id > 0) {
                $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $info_unit->codigo_clasificador_siat)->where('tipo_clasificador', 'unidadMedida')->first();
            } else {
                $info_par_unit['codigo_clasificador'] = "58";
                $info_par_unit['descripcion'] = "UNIDAD (SERVICIOS)";
            }
            if ($data_cliente->codigo_documento_sector == 13) {
                // FACTURA SERVICIOS
                $data_o[$nro_prod_sales] = [
                    '' . ($pos_setting->nit_emisor),
                    '' . $pos_setting->razon_social_emisor,
                    '' . $data_sucursal->ciudad_municipio,
                    '' . $data_sucursal->telefono,

                    '' . $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    '' . $data_siat_cufd->sucursal,
                    '' . $data_siat_cufd->direccion,
                    '' . $data_siat_cufd->codigo_punto_venta,
                    '' . $data_cliente->created_at,

                    '' . $data_cliente->razon_social,
                    '' . $data_cliente->tipo_documento,
                    '' . $data_cliente->valor_documento,
                    '' . $complemento,
                    '' . $data_cliente->codigofijo,
                    '' . $data_cliente->email,

                    '' . $data_cliente->tipo_metodo_pago,
                    '' . $nro_tarjeta,
                    '' . number_format($data_venta->grand_total, 2, '.', ''),
                    '' . number_format(($data_venta->grand_total - $data_gift_card->amount), 2, '.', ''),
                    '' . 1,
                    '' . 1,
                    '' . number_format($data_venta->grand_total, 2, '.', ''),

                    '' . number_format($data_venta->order_discount, 2, '.', ''),
                    '' . $data_cliente->codigo_excepcion,
                    // cafc
                    '',
                    '' . $data_leyenda->descripcion_leyenda,
                    '' . $user = $data_cliente->usuario,
                    '' . $data_cliente->codigo_documento_sector,

                    '' . $data_cliente->mes,
                    '' . $data_cliente->gestion,
                    '' . $data_cliente->ciudad,
                    '' . $data_cliente->zona,
                    '' . $data_cliente->categoria,
                    '' . $data_cliente->numero_medidor,
                    '' . $data_cliente->lectura_medidor_anterior,
                    '' . $data_cliente->lectura_medidor_actual,
                    '' . $data_cliente->domicilio_cliente,
                    '' . $data_cliente->consumo_periodo,

                    '' . $data_cliente->beneficiario_ley_1886,
                    '' . $data_cliente->monto_descuento_ley_1886,
                    '' . $data_cliente->monto_descuento_tarifa_dignidad,

                    '' . $data_cliente->tasa_aseo,
                    '' . $data_cliente->tasa_alumbrado,
                    '' . $data_cliente->otras_tasas,

                    '' . $data_cliente->ajuste_no_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_no_sujeto_iva,

                    '' . $data_cliente->ajuste_sujeto_iva,
                    '' . $data_cliente->detalle_ajuste_sujeto_iva,

                    '' . $data_cliente->otros_pagos_no_sujeto_iva,
                    '' . $data_cliente->detalle_otros_pagos_no_sujeto_iva,

                    // Detalle producto
                    '' . $info_product->codigo_actividad,
                    '' . $info_product->codigo_producto_servicio,
                    '' . $info_product->code,
                    '' . $info_product->name,
                    '' . $product_sales->qty,
                    '' . $info_par_unit['codigo_clasificador'],
                    '' . number_format($product_sales->net_unit_price, 2, '.', ''),
                    '' . number_format($product_sales->discount, 2, '.', ''),
                    '' . number_format($product_sales->total, 2, '.', ''),
                    '' . $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 1) {
                // factura compra-venta
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->created_at,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->codigofijo,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2, '.', ''),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2, '.', ''),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2, '.', ''),
                    number_format($data_gift_card->amount, 2, '.', ''),
                    number_format($data_venta->order_discount, 2, '.', ''),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    $data_cliente->codigo_documento_sector,

                    //Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2, '.', ''),
                    number_format($product_sales->discount, 2, '.', ''),
                    number_format($product_sales->total, 2, '.', ''),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
            if ($data_cliente->codigo_documento_sector == 2) {
                // Alquiler
                $data_o[$nro_prod_sales] = [
                    ($pos_setting->nit_emisor),
                    $pos_setting->razon_social_emisor,
                    $data_sucursal->ciudad_municipio,
                    $data_sucursal->telefono,

                    $data_cliente->nro_factura,
                    // cuf
                    '',
                    // cufd
                    '',
                    $data_siat_cufd->sucursal,
                    $data_siat_cufd->direccion,
                    $data_siat_cufd->codigo_punto_venta,
                    $data_cliente->created_at,

                    $data_cliente->razon_social,
                    $data_cliente->tipo_documento,
                    $data_cliente->valor_documento,
                    $complemento,
                    $data_cliente->customer_id,
                    $data_cliente->email,

                    $data_cliente->tipo_metodo_pago,
                    $nro_tarjeta,
                    number_format($data_venta->grand_total, 2, '.', ''),
                    number_format(($data_venta->grand_total - $data_gift_card->amount), 2, '.', ''),
                    1,
                    1,
                    number_format($data_venta->grand_total, 2, '.', ''),
                    number_format($data_gift_card->amount, 2, '.', ''),
                    number_format($data_venta->order_discount, 2, '.', ''),
                    $data_cliente->codigo_excepcion,
                    '',
                    $data_leyenda->descripcion_leyenda,
                    $user = $data_cliente->usuario,
                    $data_cliente->codigo_documento_sector,
                    $data_cliente->glosa_periodo_facturado,

                    // Detalle producto
                    $info_product->codigo_actividad,
                    $info_product->codigo_producto_servicio,
                    $info_product->code,
                    $info_product->name,
                    $product_sales->qty,
                    $info_par_unit['codigo_clasificador'],
                    number_format($info_product->price, 2, '.', ''),
                    number_format($product_sales->discount, 2, '.', ''),
                    number_format($product_sales->total, 2, '.', ''),
                    '',
                    '',
                    $info_par_unit['descripcion'],
                ];
            }
        }
        return $data_o;
    }

    private function textoEncabezadoFacturaMasivaCSV_servicios()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            // "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            // "glosa_periodo_facturado",
            "mes",
            "gestion",
            "ciudad",
            "zona",
            "categoria",
            "numeroMedidor",
            "lecturaMedidorAnterior",
            "lecturaMedidorActual",
            "domicilioCliente",
            "consumoPeriodo",
            "beneficiarioLey1886",
            "montoDescuentoLey1886",
            "montoDescuentoTarifaDignidad",
            "tasaAseo",
            "tasaAlumbrado",
            "otrasTasas",
            "ajusteNoSujetoIva",
            "DetalleAjusteNoSujetoIva",
            "AjusteSujetoIva",
            "DetalleAjusteSujetoIva",
            "OtrosPagosNoSujetoIva",
            "DetalleOtrosPagosNoSujetoIva",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "nombreUnidad"
        ];
    }

    public function textoEncabezadoFacturaMasivaCSV_compraVenta()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "numeroSerie",
            "numeroImei",
            "nombreUnidadMedida"
        ];
    }

    public function textoEncabezadoFacturaMasivaCSV_alquiler()
    {
        return [
            "nitEmisor",
            "razonSocialEmisor",
            "municipio",
            "telefono",
            "numeroFactura",
            "cuf",
            "cufd",
            "codigoSucursal",
            "direccion",
            "codigoPuntoVenta",
            "fechaEmision",
            "nombreRazonSocial",
            "codigoTipoDocumentoIdentidad",
            "numeroDocumento",
            "complemento",
            "codigoCliente",
            "email",
            "codigoMetodoPago",
            "numeroTarjeta",
            "montoTotal",
            "montoTotalSujetoIva",
            "codigoMoneda",
            "tipoCambio",
            "montoTotalMoneda",
            "montoGiftCard",
            "descuentoAdicional",
            "codigoExcepcion",
            "cafc",
            "leyenda",
            "usuario",
            "codigoDocumentoSector",
            "periodoFacturado",
            "actividadEconomica",
            "codigoProductoSin",
            "codigoProducto",
            "descripcion",
            "cantidad",
            "unidadMedida",
            "precioUnitario",
            "montoDescuento",
            "subTotal",
            "numeroSerie",
            "numeroImei",
            "nombreUnidad"
        ];
    }

    // funcion para verificar el estado del envío de un paquete específico MASIVA
    public function verificarEstadoPaqueteMasiva($factura_masiva_paquete_id)
    {
        $data_f_paquete = FacturaMasivaPaquetes::where('id', $factura_masiva_paquete_id)->first();
        $factura_masiva_id = $data_f_paquete->factura_masiva_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/factura.masiva.validacion';

        $data_control = FacturaMasiva::where('id', $factura_masiva_id)->first();
        $registro_cufd_valido = SiatCufd::where('estado', true)->where('codigo_punto_venta', $data_control->codigo_punto_venta)->where('sucursal', $data_control->sucursal)->orderBy('fecha_registro', 'desc')->first();

        log::info($data_control);

        // query o body
        $query = [
            'codigoDocumento' => $data_control->codigo_documento_sector,
            'tipoFacturaDocumento' => 1,

            'nit' => $pos_setting->nit_emisor,
            'codigoRecepcion' => $data_f_paquete->codigo_recepcion,
            'codigoControl' => $registro_cufd_valido->codigo_control,
            'cufd' => $registro_cufd_valido->codigo_cufd,

            'cuis' => $data_control->cuis,
            'sucursal' => $data_control->sucursal,
            'codigoPuntoVenta' => $data_control->codigo_punto_venta,
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        log::info($host . $path, $query);
        return $response;
    }

    // obtenerArreglo de ventas enviadas en paquetesRecepción
    public function obtenerVentasEnviadasEnPaquetesModoContingencia($control_contingencia_paquete_id)
    {
        $data_c_contingencia_paquete = ControlContingenciaPaquetes::where('id', $control_contingencia_paquete_id)->first();
        $control_contingencia_id = $data_c_contingencia_paquete->control_contingencia_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/consultafacturasrecepcion';

        $data_control = ControlContingencia::where('id', $control_contingencia_id)->first();
        $registro_cufd_valido = SiatCufd::where('estado', true)->where('codigo_punto_venta', $data_control->codigo_punto_venta)->where('sucursal', $data_control->sucursal)->orderBy('fecha_registro', 'desc')->first();

        $listas = json_decode($data_c_contingencia_paquete->arreglo_ventas, true);
        Log::info("El arreglo de listas para VALIDAR_PAQUETE es => " . json_encode($listas['CONTINGENCIA']));
        $array_lista = $listas['CONTINGENCIA'];

        if ($data_control->codigo_evento > 4) {
            // si evento es mayor a 4, se precisa el cafc, y el nro_factura es manual
            $data_inicial = CustomerSale::where('sale_id', $array_lista[0])->first();
            $data_final = CustomerSale::where('sale_id', end($array_lista))->first();
            $nro_factura_inicial = $data_inicial->nro_factura_manual;
            $nro_factura_final = $data_final->nro_factura_manual;
        } else {
            $data_inicial = CustomerSale::where('sale_id', $array_lista[0])->first();
            $data_final = CustomerSale::where('sale_id', end($array_lista))->first();
            $nro_factura_inicial = $data_inicial->nro_factura;
            $nro_factura_final = $data_final->nro_factura;
        }

        // query o body
        $query = [
            'documentoSector' => $data_control->codigo_documento_sector,

            'nit' => $pos_setting->nit_emisor,

            'sucursal' => $data_control->sucursal,
            'puntoVenta' => $data_control->codigo_punto_venta,

            'cufdEvento' => $data_control->cufd_evento,
            'factura_inicial' => $nro_factura_inicial,
            'factura_final' => $nro_factura_final
        ];

        log::info('Endpoint para obtenerArregloDeVentas tipoContingencia => ' . $host . $path, $query);

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path, $query);
        } catch (\Exception $e) {
            Log::error("ERROR DE CONEXIÓN CON SERVIDOR SIAT (consultafacturasrecepcion): " . $e->getMessage());
            return false;
        }

        if (!$response->successful()) {
            Log::error("obtenerVentasEnviadasEnPaquetesModoContingencia - HTTP Status: " . $response->status());
            Log::error("Response => " . json_encode($response->json(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return false;
        }

        $item = $response->json();

        $respuesta = $this->actualizarEstadoDeLasVentasPaquete($item, $data_c_contingencia_paquete, $data_control);
        return $respuesta;
    }

    public function actualizarEstadoDeLasVentasPaquete($response, $data_paquete, $data_control)
    {

        $ventas = $response['ENTITIES'];
        $bandera = false;
        foreach ($ventas as $value) {
            if ($data_control->codigo_evento > 4) {
                $data_customer_sale = CustomerSale::where('sucursal', $value['codigoSucursal'])
                    ->where('codigo_punto_venta', $value['codigoPuntoVenta'])
                    ->where('nro_factura_manual', $value['numeroFactura'])
                    ->where('codigo_documento_sector', $data_control->codigo_documento_sector)
                    ->first();
            } else {
                $data_customer_sale = CustomerSale::where('sucursal', $value['codigoSucursal'])
                    ->where('codigo_punto_venta', $value['codigoPuntoVenta'])
                    ->where('nro_factura', $value['numeroFactura'])
                    ->where('codigo_documento_sector', $data_control->codigo_documento_sector)
                    ->first();
            }
            $data_customer_sale->codigo_recepcion = $value['codigo_recepcion'];
            // $data_customer_sale->xml = $value['xml_factura'];
            $data_customer_sale->cuf = $value['cuf'];
            $data_customer_sale->codigo_cufd = $value['cufd'];
            $data_customer_sale->estado_factura = 'FACTURADA';
            $data_customer_sale->save();

            $bandera = true;
        }
        return $bandera;
    }

    public function actualizarEstadoDeLasVentasPaqueteMasivo($response, $data_paquete, $data_control)
    {

        $ventas = $response['ENTITIES'];
        $bandera = false;
        foreach ($ventas as $value) {
            $data_customer_sale = CustomerSale::where('sucursal', $value['codigoSucursal'])
                ->where('codigo_punto_venta', $value['codigoPuntoVenta'])
                ->where('nro_factura', $value['numeroFactura'])
                ->where('codigo_documento_sector', $data_control->codigo_documento_sector)
                ->first();
            $data_customer_sale->codigo_recepcion = $value['codigo_recepcion'];
            //$data_customer_sale->xml = $value['xml_factura'];
            $data_customer_sale->cuf = $value['cuf'];
            $data_customer_sale->codigo_cufd = $value['cufd'];
            $data_customer_sale->estado_factura = 'FACTURADA';
            $data_customer_sale->save();

            $bandera = true;
        }
        return $bandera;
    }


    // Tipo Masivo
    public function obtenerVentasEnviadasEnPaquetesModoMasivo($factura_masiva_paquete_id)
    {
        $data_factura_masiva_paquete = FacturaMasivaPaquetes::where('id', $factura_masiva_paquete_id)->first();
        $factura_masiva_id = $data_factura_masiva_paquete->factura_masiva_id;

        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/consultafacturasrecepcion_masivo';


        $data_control = FacturaMasiva::where('id', $factura_masiva_id)->first();

        // query o body
        $query = [
            'documentoSector' => $data_control->codigo_documento_sector,

            'nit' => $pos_setting->nit_emisor,
            'codigoRecepcion' => $data_factura_masiva_paquete->codigo_recepcion,

            'sucursal' => $data_control->sucursal,
            'puntoVenta' => $data_control->codigo_punto_venta,
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        log::info('Endpoint para obtenerArregloDeVentas tipoMasivo => ' . $host . $path, $query);

        $item = $response->json();

        $respuesta = $this->actualizarEstadoDeLasVentasPaqueteMasivo($item, $data_factura_masiva_paquete, $data_control);
        //$respuesta = $this->anularMasivamente($item);
        return $respuesta;
    }


    public function anularMasivamente($response)
    {
        $ventas = $response['ENTITIES'];
        $bandera = false;
        foreach ($ventas as $value) {
            $res = $this->anularFactura($value['cuf'], 1, true);
            $bandera = true;
        }
        return $bandera;
    }

    public function buscarFacturas($filtro)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/facturasporsucursal';
        // query o body
        $query = [
            'cuf' => $filtro['cuf'],
            'documentoSector' => $filtro['documentoSector'],
            'fechaInicial' => $filtro['fechaInc'],
            'fechaFinal' => $filtro['fechaFin'],
            'nit' => $pos_setting->nit_emisor,
            'numeroFactura' => $filtro['numeroFactura'],
            'opcionBusqueda' => $filtro['opcion'],
            'puntoVenta' => $filtro['puntoVenta'],
            'sucursal' => $filtro['sucursal'],
            'valorBusqueda' => $filtro['valor'],
        ];
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);
        log::info("URL => " . $host . $path);
        log::info("Body => " . json_encode($query));
        log::info("Response => " . json_encode($response->successful()));
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('facturas' => $data['ENTITIES'], 'status' => true);
        } else {
            $error = $response->json();
            if (is_null($error)) {
                $respuesta = array('mensaje' => 'Sin respuesta del servidor SIAT.', 'status' => false);
            } elseif (isset($error['error'])) {
                $respuesta = array('mensaje' => $error['error'], 'status' => false);
            } else {
                $titulo_error = $error['status'] ?? $response->status();
                if ($titulo_error == 500) {
                    $respuesta = array('mensaje' => 'Error interno del servidor.', 'status' => false);
                } elseif ($titulo_error == 400) {
                    $mensajes_error = $error['title'] ?? 'Solicitud inválida.';
                    $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
                } else {
                    $respuesta = array('mensaje' => 'Error desconocido del servidor SIAT.', 'status' => false);
                }
            }
            log::warning('Error! archivo SiatTrait, buscarFacturas => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function buscarFacturasxLibro($filtro)
    {
        $pos_setting = PosSetting::latest()->first();
        
        // Validar que exista configuración
        if (!$pos_setting) {
            Log::error('No se encontró configuración de POS');
            return array(
                'mensaje' => 'Configuración de POS no encontrada',
                'status' => false,
                'facturas' => array(),
                'total' => 0
            );
        }
        
        // Validar que exista token
        $token = Session::get('token_siat');
        if (!$token) {
            Log::warning('Token SIAT no disponible, intentando obtener nuevo token');
            $this->getToken();
            $token = Session::get('token_siat');
            
            if (!$token) {
                Log::error('No se pudo obtener token SIAT');
                return array(
                    'mensaje' => 'No hay autenticación SIAT. Por favor, inicie sesión nuevamente.',
                    'status' => false,
                    'facturas' => array(),
                    'total' => 0
                );
            }
        }
        
        $bearer = 'Bearer ' . $token;
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/reportedeventas';
        
        // Configuración de filas
        if (isset($filtro['fila']) && $filtro['fila'] == -1) {
            $filtro['fila'] = Session::get('total_fila', 10);
        }
        
        // Construcción del JSON mejorado según el ejemplo
        $query = [
            'cuf' => isset($filtro['cuf']) ? $filtro['cuf'] : '',
            'documentoSector' => isset($filtro['documentoSector']) ? $filtro['documentoSector'] : '1',
            'fechaInicial' => isset($filtro['fechaInc']) ? $filtro['fechaInc'] : '',
            'fechaFinal' => isset($filtro['fechaFin']) ? $filtro['fechaFin'] : '',
            'nit' => $pos_setting->nit_emisor ?? '',
            'numeroFactura' => isset($filtro['numeroFactura']) ? (int)$filtro['numeroFactura'] : 0,
            'opcionBusqueda' => isset($filtro['opcion']) ? $filtro['opcion'] : 'razonSocial',
            'puntoVenta' => isset($filtro['puntoVenta']) ? (string)$filtro['puntoVenta'] : '0',
            'sucursal' => isset($filtro['sucursal']) ? (string)$filtro['sucursal'] : '0',
            'valorBusqueda' => isset($filtro['valor']) ? $filtro['valor'] : '',
            'estado' => isset($filtro['estadoFactura']) ? $filtro['estadoFactura'] : 'T',
            'pagina' => isset($filtro['pagina']) ? (string)$filtro['pagina'] : '0',
            'filas' => isset($filtro['fila']) ? (string)$filtro['fila'] : '10',
        ];

        try {
            Log::info("===== buscarFacturasxLibro REQUEST =====");
            Log::info("URL: " . $host . $path);
            Log::info("Query params:", $query);
            Log::info("Token disponible: " . (!empty($token) ? 'SI' : 'NO'));
            
            $response = Http::timeout(90)->withHeaders([
                'Authorization' => $bearer,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])->post($host . $path, $query);

            Log::info("Response status: " . $response->status());
            Log::info("Response headers:", $response->headers());
            
            $respuesta = [];
            
            if ($response->successful()) {
                $data = $response->json();
                Log::info("Response data recibida:", $data);
                
                // Verificar que la respuesta tenga la estructura esperada
                if (isset($data['ENTITIES']) && isset($data['TOTAL_FILAS'])) {
                    Log::info("Estructura válida - Total filas: " . $data['TOTAL_FILAS']);
                    $respuesta = array(
                        'facturas' => is_array($data['ENTITIES']) ? $data['ENTITIES'] : [],
                        'status' => true,
                        'total' => intval($data['TOTAL_FILAS'])
                    );
                } else {
                    Log::warning('Respuesta exitosa pero estructura inesperada');
                    Log::warning('Keys disponibles: ' . implode(', ', array_keys($data)));
                    Log::warning('Data completa:', $data);
                    $respuesta = array(
                        'mensaje' => 'Estructura de respuesta inválida',
                        'status' => false,
                        'facturas' => array(),
                        'total' => 0
                    );
                }
            } else {
                $statusCode = $response->status();
                $errorBody = $response->body();
                
                Log::error("Error HTTP {$statusCode} en buscarFacturasxLibro");
                Log::error("Response body: " . $errorBody);
                
                // Intentar parsear el error como JSON
                try {
                    $error = $response->json();
                    $mensaje_error = isset($error['title']) ? $error['title'] : 
                                   (isset($error['message']) ? $error['message'] : 'Error desconocido');
                } catch (\Exception $e) {
                    $mensaje_error = "Error del servidor (HTTP {$statusCode})";
                }
                
                $respuesta = array(
                    'mensaje' => $mensaje_error,
                    'status' => false,
                    'facturas' => array(),
                    'total' => 0
                );
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::error('Error de conexión en buscarFacturasxLibro: ' . $e->getMessage());
            $respuesta = array(
                'mensaje' => 'No se pudo conectar con el servidor de facturación',
                'status' => false,
                'facturas' => array(),
                'total' => 0
            );
        } catch (\Exception $e) {
            Log::error('Excepción en buscarFacturasxLibro: ' . $e->getMessage());
            $respuesta = array(
                'mensaje' => 'Error inesperado: ' . $e->getMessage(),
                'status' => false,
                'facturas' => array(),
                'total' => 0
            );
        }

        return $respuesta;
    }

    public function pagarFactura($dataPago)
    {
        $factura = $this->getFacturaData($dataPago['cuf']);
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_cobranza;
        $path = '/cobranzas/v1/pagar/facturaindividual';

        $sucursal = SiatSucursal::where([['sucursal', $factura['codigoSucursal'], ['estado', true]]])->first();
        // query o body
        $query = [
            'cuf' => $dataPago['cuf'],
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $factura['codigoSucursal'],
            'dpto' => $sucursal->departamento,
            'ciudad' => $sucursal->ciudad_municipio,
            'entidadFinanciera' => $sucursal->nombre,
            'entidadCobranza' => "EPSA MANCHACO",
            'agencia' => $sucursal->domicilio_tributario,
            'operador' => Auth::user()->name,
            'fechaTransaccion' => $dataPago['fecha'],
            'horaTransaccion' => $dataPago['hora'],
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("pagar factura => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('factura' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, pagarFactura => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function revertirPagoFactura($dataPago)
    {
        $factura = $this->getFacturaData($dataPago['cuf']);
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_cobranza;
        $path = '/cobranzas/v1/pagar/reviertepagoindividual';
        // query o body
        $query = [
            'cuf' => $dataPago['cuf'],
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $factura['codigoSucursal'],
            'operador' => Auth::user()->name,
            'observaciones' => $dataPago['observaciones']
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("revertirPagoFactura => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('factura' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, revertirPagoFactura => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function getFacturaData(string $cuf)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1?cuf=' . $cuf;
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path);
        $respuesta = [];
        if ($response->successful()) {
            $respuesta = $response->json();
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            $respuesta = null;
            log::warning('Error! archivo SiatTrait, getFactura => ');
            log::warning($error);
        }

        return $respuesta;
    }

    /**
     * Intento integral para obtener datos de factura por CUF.
     * Primero consulta SIAT (getFacturaData). Si no hay respuesta, busca en la BD local (customer_sales).
     * Retorna null si no encuentra nada.
     */
    public function datosFacturaByCuf(string $cuf)
    {
        // Intentar consulta directa a SIAT
        $factura = $this->getFacturaData($cuf);
        if ($factura) {
            return ['ESTADO' => 'OK', 'ENTITY' => $factura, 'MENSAJE' => ''];
        }

        // Fallback local: buscar en customer_sales
        $customer_sale = \App\CustomerSale::where('cuf', $cuf)->first();
        if (!$customer_sale) return null;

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

        return ['ESTADO' => 'OK', 'ENTITY' => $entity, 'MENSAJE' => ''];
    }

    public function reporteFacturaCobrada($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/facturascobradas';

        $sucursal = SiatSucursal::where([['sucursal', $dataFilter['sucursal'], ['estado', true]]])->first();
        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursal'],
            'puntoVenta' => $dataFilter['puntoVenta'],
            'entidad_financiera' => $sucursal->nombre,
            'operador' => $dataFilter['usuario'],
            'fecha' => $dataFilter['fecha'],
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("reporteFacturaCobrada => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('pdf' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => 'Error interno del servidor. ' . $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, reporteFacturaCobrada => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function reporteFacturaRevertida($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_cobranza;
        $path = '/reportes/v1/exportafacturasrevertidas';

        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursal'],
            'operador' => $dataFilter['usuario'],
            'fecha' => $dataFilter['fecha'],
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("reporteFacturaRevertida => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('pdf' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => 'Error interno del servidor. ' . $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, reporteFacturaRevertida => ');
            log::warning($error);
        }

        return $respuesta;
    }
    public function reporteArqueoGeneral($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/arqueogeneral';
        $user = Auth::user();
        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursal'],
            'operador' => $user->name,
            'fecha_inicial' => $dataFilter['fechaInicial'],
            'fecha_final' => $dataFilter['fechaFin'],
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("reporteArqueoCaja => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('pdf' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => 'Error interno del servidor. ' . $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, reporteArqueoCaja => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function reporteArqueoCategoria($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/arqueogeneralcategoria';
        $user = Auth::user();
        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursal'],
            'operador' => $user->name,
            'fecha_inicial' => $dataFilter['fechaInicial'],
            'fecha_final' => $dataFilter['fechaFin'],
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("reporteArqueoCaja => " . $host . $path, $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('pdf' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => 'Error interno del servidor. ' . $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'factura' => array(),);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            }
            log::warning('Error! archivo SiatTrait, reporteArqueoCaja => ');
            log::warning($error);
        }

        return $respuesta;
    }

    /**
     * Prepara el cuerpo JSON según normativa SIAT (Documento Sector 24 - Nota de Crédito-Débito).
     *
     * @param int $id ID de la venta
     * @param array $factura Datos de la factura original
     * @param array $list_return Lista de ítems devueltos
     * @param Customer $lims_customer_data Datos del cliente
     * @param array $options Opciones adicionales
     * @return array
     */
    public function prepararNotaCreditoDebito($id, $factura, $list_return, $lims_customer_data, $options = [])
    {
        $venta_id = $id;
        $pos_setting = PosSetting::latest()->first() ?? PosSetting::withoutGlobalScope('company')->latest()->first();
        $modo_centralizado = ($pos_setting->cufd_centralizado ?? 0) == 1;

        $data_venta = Sale::where('id', $venta_id)->first() ?? Sale::withoutGlobalScope('company')->where('id', $venta_id)->first();
        $data_cliente = CustomerSale::where('sale_id', $venta_id)->first() ?? CustomerSale::withoutGlobalScope('company')->where('sale_id', $venta_id)->first();
        $data_biller = $data_venta ? Biller::where([['id', $data_venta->biller_id], ['is_active', true]])->first() : null;

        $target_sucursal = $options['sucursal'] ?? ($data_cliente->sucursal ?? ($data_biller->sucursal ?? 0));
        $target_pv = $options['codigo_punto_venta'] ?? ($data_cliente->codigo_punto_venta ?? ($data_biller->punto_venta_siat ?? 0));

        $data_p_venta = SiatPuntoVenta::where([
            'sucursal' => $target_sucursal,
            'codigo_punto_venta' => $target_pv
        ])->first();

        if (!$data_p_venta) {
            $data_p_venta = SiatPuntoVenta::where('sucursal', $target_sucursal)->first()
                ?? SiatPuntoVenta::where('codigo_punto_venta', $target_pv)->first()
                ?? SiatPuntoVenta::first();
        }

        if (!$data_p_venta) {
            Log::error("prepararNotaCreditoDebito - No se encontró SiatPuntoVenta para sucursal={$target_sucursal} codigoPuntoVenta={$target_pv}");
            return ['status' => false, 'mensaje' => 'No se encontró el Punto de Venta SIAT para la sucursal ' . $target_sucursal . ' y punto ' . $target_pv . '.'];
        }

        if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }

        $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
            ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
            ->where('estado', true)
            ->orderBy('fecha_registro', 'desc')
            ->first();

        if (!$data_siat_cufd) {
            $data_siat_cufd = SiatCufd::withoutGlobalScope('company')
                ->where('sucursal', $data_p_venta->sucursal)
                ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                ->where('estado', true)
                ->orderBy('fecha_registro', 'desc')
                ->first();
        }

        if (!$data_siat_cufd && !$modo_centralizado) {
            Log::error("prepararNotaCreditoDebito - No se encontró CUFD vigente para sucursal={$data_p_venta->sucursal} codigoPuntoVenta={$data_p_venta->codigo_punto_venta}");
            return ['status' => false, 'mensaje' => 'No se encontró un CUFD vigente para la sucursal ' . $data_p_venta->sucursal . ' y punto de venta ' . $data_p_venta->codigo_punto_venta . '. Debe renovar el CUFD.'];
        }

        $data_sucursal = SiatSucursal::where('sucursal', $data_p_venta->sucursal)->first();
        if (!$data_sucursal) {
            $data_sucursal = (object)[
                'ciudad_municipio' => 'LA PAZ',
                'telefono' => $data_biller->phone_number ?? '0',
                'direccion' => ''
            ];
        }

        $correlativo_notafiscal = 1;
        if (!empty($data_p_venta->correlativo_nota_debcred) && $data_p_venta->correlativo_nota_debcred > 0) {
            $correlativo_notafiscal = (int) $data_p_venta->correlativo_nota_debcred;
        }

        // Auto-sincronizar correlativo si en customer_sales ya existen notas con número mayor o igual
        $max_existente = CustomerSale::withoutGlobalScope('company')
            ->where('codigo_documento_sector', 24)
            ->where('sucursal', $data_p_venta->sucursal)
            ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
            ->max('nro_factura');

        if ($max_existente && $correlativo_notafiscal <= $max_existente) {
            $correlativo_notafiscal = (int) $max_existente + 1;
            Log::info("prepararNotaCreditoDebito - Sincronizado correlativo_nota_debcred a {$correlativo_notafiscal} (max existente: {$max_existente})");
        }

        $leyendas = SiatLeyendaFactura::all();
        $data_leyenda = $this->pickRandomLeyenda($leyendas);

        $rawFechaFactura = $factura['fechaEmision'] ?? null;
        if (!empty($rawFechaFactura)) {
            $fechaemision = date("Y/m/d H:i:s.000", strtotime($rawFechaFactura));
        } else {
            $fechaemision = date("Y/m/d H:i:s.000");
        }

        // Construir mapa de ítems originales para heredar actividadEconomica y codigoProductoSin
        $orig_items_map = [];
        $list_items = [];
        if (isset($factura["detalle"]) && is_array($factura["detalle"]) && count($factura["detalle"]) > 0) {
            foreach ($factura["detalle"] as $item) {
                $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $item["unidadMedida"])
                    ->where('tipo_clasificador', 'unidadMedida')->first();
                $item_orig = [
                    "actividadEconomica" => (string) ($item["actividadEconomica"] ?? ''),
                    "cantidad" => (float) $item["cantidad"],
                    "codigoDetalleTransaccion" => 1,
                    "codigoProducto" => (string) $item["codigoProducto"],
                    "codigoProductoSin" => (int) ($item["codigoProductoSin"] ?? 0),
                    "descripcion" => $item["descripcion"],
                    "montoDescuento" => number_format((float) ($item["montoDescuento"] ?? 0), 2, '.', ''),
                    "precioUnitario" => number_format((float) $item["precioUnitario"], 2, '.', ''),
                    "subTotal" => number_format((float) $item["subTotal"], 2, '.', ''),
                    "unidadMedida" => (int) ($info_par_unit ? $info_par_unit->codigo_clasificador : ($item["unidadMedida"] ?? 58)),
                    "nombreUnidadMedida" => $info_par_unit ? $info_par_unit->descripcion : ($item["nombreUnidadMedida"] ?? 'UNIDAD'),
                ];
                $list_items[] = $item_orig;
                $orig_items_map[trim((string)$item['codigoProducto'])] = $item;
            }
        } elseif ($data_venta && $data_venta->productSales) {
            // Reconstrucción local desde productSales si SIAT no retornó detalle
            foreach ($data_venta->productSales as $ps) {
                $product = $ps->product;
                $unit_id_val = 58;
                $unit_name_val = 'UNIDAD';
                if ($ps->sale_unit_id) {
                    $u = Unit::find($ps->sale_unit_id);
                    if ($u) {
                        $unit_id_val = $u->codigo_clasificador_siat ?? 58;
                        $unit_name_val = $u->unit_name;
                    }
                } elseif ($product && $product->unit) {
                    $unit_id_val = $product->unit->codigo_clasificador_siat ?? 58;
                    $unit_name_val = $product->unit->unit_name;
                }

                $pro_code = $product ? (string) $product->code : 'PROD-' . $ps->product_id;
                $act = $product && !empty($product->codigo_actividad) ? (string) $product->codigo_actividad : '477300';
                $sin = $product && !empty($product->codigo_producto_servicio) ? (int) $product->codigo_producto_servicio : 99100;
                $cant_orig = (float) $ps->qty;
                $pu_orig = (float) $ps->net_unit_price;
                $desc_orig = (float) ($ps->discount ?? 0);
                $sub_orig = round(($cant_orig * $pu_orig) - $desc_orig, 2);

                $item_orig = [
                    "actividadEconomica" => $act,
                    "cantidad" => $cant_orig,
                    "codigoDetalleTransaccion" => 1,
                    "codigoProducto" => $pro_code,
                    "codigoProductoSin" => $sin,
                    "descripcion" => $product ? $product->name : ('Producto ' . $ps->product_id),
                    "montoDescuento" => number_format($desc_orig, 2, '.', ''),
                    "precioUnitario" => number_format($pu_orig, 2, '.', ''),
                    "subTotal" => number_format($sub_orig, 2, '.', ''),
                    "unidadMedida" => (int) $unit_id_val,
                    "nombreUnidadMedida" => $unit_name_val,
                ];
                $list_items[] = $item_orig;
                $orig_items_map[trim($pro_code)] = $item_orig;
                $orig_items_map[(string)$ps->product_id] = $item_orig;
            }
        }

        // Procesar ítems devueltos (codigoDetalleTransaccion = 2)
        $montoTotalDevuelto = 0;
        $montoDescuentoCreditoDebito = 0;

        foreach ($list_return as $item_return) {
            $cant = (float) ($item_return['cantidad'] ?? $item_return['qty'] ?? 0);
            $pu = (float) ($item_return['precioUnitario'] ?? $item_return['net_unit_price'] ?? 0);
            $pro_code = trim((string)($item_return['codigoProducto'] ?? $item_return['product_code'] ?? ''));

            // Buscar en mapa original para heredar códigos fiscales exactos
            $orig = $orig_items_map[$pro_code] ?? null;
            if (!$orig && !empty($item_return['product_id'])) {
                $orig = $orig_items_map[(string)$item_return['product_id']] ?? null;
            }
            if (!$orig && !empty($item_return['product_id'])) {
                $p = Product::find($item_return['product_id']) ?? Product::withoutGlobalScope('company')->find($item_return['product_id']);
                if ($p && isset($orig_items_map[trim($p->code)])) {
                    $orig = $orig_items_map[trim($p->code)];
                }
            }

            $actividad = !empty($orig['actividadEconomica']) 
                ? (string) $orig['actividadEconomica'] 
                : (!empty($item_return['actividadEconomica']) && $item_return['actividadEconomica'] != '620100' ? (string)$item_return['actividadEconomica'] : '477300');
            $codigoSin = !empty($orig['codigoProductoSin']) 
                ? (int) $orig['codigoProductoSin'] 
                : (!empty($item_return['codigoProductoSin']) && $item_return['codigoProductoSin'] != 83141 ? (int)$item_return['codigoProductoSin'] : 99100);

            // Calcular descuento proporcional
            $desc = 0;
            if (isset($item_return['montoDescuento'])) {
                $desc = (float) $item_return['montoDescuento'];
            } elseif (isset($item_return['discount'])) {
                $desc = (float) $item_return['discount'];
            } elseif ($orig && (float)($orig['cantidad'] ?? 0) > 0 && (float)($orig['montoDescuento'] ?? 0) > 0) {
                $desc_unit = (float)$orig['montoDescuento'] / (float)$orig['cantidad'];
                $desc = round($desc_unit * $cant, 2);
            }

            $subtotal_bruto = round($cant * $pu, 2);
            $subtotal_neto = round($subtotal_bruto - $desc, 2);

            $montoTotalDevuelto += $subtotal_bruto;
            $montoDescuentoCreditoDebito += $desc;

            $unidadMedida = $orig['unidadMedida'] ?? ($item_return['unidadMedida'] ?? 58);
            $info_par_unit = SiatParametricaVario::where('codigo_clasificador', $unidadMedida)
                ->where('tipo_clasificador', 'unidadMedida')->first();

            $list_items[] = [
                "actividadEconomica" => $actividad,
                "cantidad" => $cant,
                "codigoDetalleTransaccion" => 2,
                "codigoProducto" => $pro_code ?: ($orig['codigoProducto'] ?? '1'),
                "codigoProductoSin" => $codigoSin,
                "descripcion" => $item_return['descripcion'] ?? $item_return['product_name'] ?? ($orig['descripcion'] ?? 'Producto'),
                "montoDescuento" => number_format((float) $desc, 2, '.', ''),
                "precioUnitario" => number_format((float) $pu, 2, '.', ''),
                "subTotal" => number_format((float) $subtotal_neto, 2, '.', ''),
                "unidadMedida" => (int) ($info_par_unit ? $info_par_unit->codigo_clasificador : $unidadMedida),
                "nombreUnidadMedida" => $info_par_unit ? $info_par_unit->descripcion : ($item_return['nombreUnidadMedida'] ?? ($orig['nombreUnidadMedida'] ?? 'UNIDAD')),
            ];
        }

        // Normativa SIAT (Documento Sector 24 - Nota de Crédito-Débito):
        // montoTotalDevuelto: suma total bruta de los productos devueltos
        // montoDescuentoCreditoDebito: descuento proporcional correspondiente a los productos devueltos
        // montoSujetoAjuste: monto neto sujeto a ajuste = montoTotalDevuelto - montoDescuentoCreditoDebito
        // En la especificación XML SIAT (Validación Error 1031 de Impuestos Nacionales),
        // el campo 'montoEfectivoCreditoDebito' es estrictamente el EFECTO FISCAL IVA (13% del monto sujeto a ajuste):
        $montoSujetoAjuste = round($montoTotalDevuelto - $montoDescuentoCreditoDebito, 2);
        $montoIVA = round($montoSujetoAjuste * 0.13, 2);
        $montoEfectivoCreditoDebito = $montoIVA; // SIAT Error 1031 exige el 13% en este campo XML

        $codigo_cufd_val = $modo_centralizado ? "" : ($data_siat_cufd->codigo_cufd ?? '');
        $direccion_val = $data_siat_cufd->direccion ?? ($data_sucursal->direccion ?? '');

        $montoTotalOriginal = (float) ($factura['montoTotalMoneda'] ?? ($factura['montoTotal'] ?? ($data_venta ? $data_venta->grand_total : 0)));
        $cuf_original = $factura['cuf'] ?? ($data_cliente->cuf ?? '');

        $data_body = [
            'codigoPuntoVenta' => (int) $data_p_venta->codigo_punto_venta,
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => (int) $data_p_venta->sucursal,
            'notaFiscal' => [
                "codigoCliente" => $data_cliente->codigofijo ?? '1',
                "codigoDocumentoSector" => 24,
                "codigoExcepcion" => (int) ($data_cliente->codigo_excepcion ?? 0),
                "codigoPuntoVenta" => (int) $data_p_venta->codigo_punto_venta,
                "codigoSucursal" => (int) $data_p_venta->sucursal,
                "codigoTipoDocumentoIdentidad" => (int) ($lims_customer_data->tipo_documento ?? 1),
                "complemento" => $lims_customer_data->complemento_documento ?? '',
                "cuf" => $cuf_original,
                "cufd" => $codigo_cufd_val,
                "direccion" => $direccion_val,
                "fechaEmision" => date("Y-m-d H:i:s"),
                "fechaEmisionFactura" => $fechaemision,
                "leyenda" => $data_leyenda->descripcion_leyenda ?? 'Ley N° 453: Los servicios deben suministrarse en condiciones de inocuidad, calidad y seguridad.',
                "montoDescuentoCreditoDebito" => number_format((float) $montoDescuentoCreditoDebito, 2, '.', ''),
                "montoEfectivoCreditoDebito" => number_format((float) $montoEfectivoCreditoDebito, 2, '.', ''),
                "montoTotalDevuelto" => number_format((float) $montoTotalDevuelto, 2, '.', ''),
                "montoTotalOriginal" => number_format((float) $montoTotalOriginal, 2, '.', ''),
                "municipio" => $data_sucursal->ciudad_municipio ?? 'LA PAZ',
                "nitEmisor" => $pos_setting->nit_emisor,
                "nombreRazonSocial" => $lims_customer_data->razon_social ?? ($lims_customer_data->name ?? 'SIN NOMBRE'),
                "numeroAutorizacionCuf" => $cuf_original,
                "numeroDocumento" => $lims_customer_data->valor_documento ?? '',
                "numeroFactura" => $factura['numeroFactura'] ?? ($data_cliente->nro_factura ?? 1),
                "numeroNotaCreditoDebito" => $correlativo_notafiscal,
                'razonSocialEmisor' => $pos_setting->razon_social_emisor,
                "telefono" => $data_sucursal->telefono ?? '0',
                "usuario" => $data_cliente->usuario ?? (Auth::user()->name ?? 'ADMIN'),
                "email" => $lims_customer_data->email ?? '',
                "detalle" => $list_items,
            ],
            '_meta' => [
                'data_p_venta' => $data_p_venta,
                'data_siat_cufd' => $data_siat_cufd,
                'data_sucursal' => $data_sucursal,
                'data_leyenda' => $data_leyenda,
                'data_cliente' => $data_cliente,
                'correlativo_notafiscal' => $correlativo_notafiscal,
                'montoTotalDevuelto' => $montoTotalDevuelto,
                'montoDescuentoCreditoDebito' => $montoDescuentoCreditoDebito,
                'montoSujetoAjuste' => $montoSujetoAjuste,
                'montoEfectivoCreditoDebito' => $montoEfectivoCreditoDebito,
                'montoIVA' => $montoIVA,
            ]
        ];

        return ['status' => true, 'data_body' => $data_body];
    }

    /**
     * Envía la Nota de Crédito-Débito (Sector 24) al backend SIAT Spring Boot.
     *
     * @param array $data_body
     * @return array
     */
    public function enviarNotaCreditoDebito($data_body)
    {
        $meta = $data_body['_meta'] ?? [];
        unset($data_body['_meta']);

        $pos_setting = PosSetting::latest()->first() ?? PosSetting::withoutGlobalScope('company')->latest()->first();
        $token = Session::get('token_siat');
        if (!$token) {
            $token = $this->getToken();
        }
        $bearer = 'Bearer ' . $token;
        $host = $pos_setting->url_operaciones;
        $path = '/documento.ajuste/nota.ajuste.gestionado';

        Log::info("enviarNotaCreditoDebito - URL => " . $host . $path);
        Log::info("enviarNotaCreditoDebito - Body => " . json_encode($data_body, JSON_UNESCAPED_UNICODE));

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path, $data_body);
        } catch (\Exception $e) {
            Log::error("enviarNotaCreditoDebito - Error de conexión: " . $e->getMessage());
            return ['status' => false, 'mensaje' => 'Error de conexión con el servicio SIAT: ' . $e->getMessage()];
        }

        $http_status = $response->status();
        Log::info("enviarNotaCreditoDebito - HTTP Status => " . $http_status);
        Log::info("enviarNotaCreditoDebito - Response => " . $response->body());

        if ($response->successful()) {
            $data = $response->json();
            if (!empty($meta['data_p_venta'])) {
                $meta['data_p_venta']->correlativo_nota_debcred += 1;
                $meta['data_p_venta']->save();
            }
            return [
                'status' => true,
                'data' => $data,
                'meta' => $meta,
                'correlativo' => $meta['correlativo_notafiscal'] ?? ($data_body['notaFiscal']['numeroNotaCreditoDebito'] ?? 1)
            ];
        } else {
            $error = $response->json();
            $titulo_error = $error['status'] ?? $http_status;
            $descripcion = "";
            if (isset($error['mensajesRecepcion']) && is_array($error['mensajesRecepcion'])) {
                foreach ($error['mensajesRecepcion'] as $mensaje) {
                    $descripcion .= " Código: " . ($mensaje['codigo'] ?? '') . " - Descripción: " . ($mensaje['descripcion'] ?? '');
                }
            } elseif (isset($error['message'])) {
                $descripcion = $error['message'];
            } elseif (isset($error['title'])) {
                $descripcion = $error['title'];
            } else {
                $descripcion = $response->body();
            }

            $msj = 'Problemas en comunicación SIAT. Error ' . $titulo_error . ': ' . $descripcion;
            Log::error("enviarNotaCreditoDebito - Falló emisión SIAT => " . $msj);
            return [
                'status' => false,
                'status_code' => $titulo_error,
                'mensaje' => $msj,
                'error' => $error
            ];
        }
    }

    /**
     * Emite la Nota Fiscal de Crédito-Débito compatible con implementaciones previas.
     */
    public function generaNotaFiscal($id, $factura, $return_data, $list_return, $lims_customer_data)
    {
        $prep = $this->prepararNotaCreditoDebito($id, $factura, $list_return, $lims_customer_data);
        if (!$prep['status']) {
            return $prep;
        }

        $result = $this->enviarNotaCreditoDebito($prep['data_body']);
        if ($result['status']) {
            $data = $result['data'];
            $meta = $result['meta'] ?? [];
            $data_cliente = $meta['data_cliente'] ?? null;
            $user = Auth::user();
            $obj_cliente = new CustomerSale();
            $obj_cliente->sale_id = $id; // FIX: Se asigna el ID real de la venta
            $obj_cliente->customer_id = $lims_customer_data->id;
            $obj_cliente->razon_social = $lims_customer_data->razon_social ?? $lims_customer_data->name;
            $obj_cliente->email = $lims_customer_data->email;
            $obj_cliente->tipo_documento = $lims_customer_data->tipo_documento;
            $obj_cliente->valor_documento = $lims_customer_data->valor_documento;
            $obj_cliente->complemento_documento = $lims_customer_data->complemento_documento;
            $obj_cliente->codigo_excepcion = $data_cliente ? ($data_cliente->codigo_excepcion ?? 0) : ($lims_customer_data->codigo_excepcion ?? 0);
            $obj_cliente->codigo_documento_sector = 24;
            $obj_cliente->nro_factura = $result['correlativo'];
            $obj_cliente->tipo_caso_especial = false;
            $obj_cliente->estado_factura = "VIGENTE";
            $obj_cliente->sucursal = $meta['data_p_venta']->sucursal ?? 0;
            $obj_cliente->codigo_punto_venta = $meta['data_p_venta']->codigo_punto_venta ?? 0;
            $obj_cliente->codigo_cufd = $data['cufd'] ?? ($meta['data_siat_cufd']->codigo_cufd ?? null);
            $obj_cliente->cuf = $data['cuf'];
            $obj_cliente->codigo_recepcion = $data['codigo_recepcion'];
            $obj_cliente->xml = $data['xmlfactura'] ?? ($data['xml'] ?? '');
            $obj_cliente->usuario = $user ? $user->name : 'ADMIN';
            $obj_cliente->save();

            return ['data' => $data, 'customer_sale' => $obj_cliente, 'status' => true];
        }

        return $result;
    }

    public function anularNotaDebitoCredito($factura, $motivo, $customerSale)
    {
        $pos_setting = PosSetting::latest()->first() ?? PosSetting::withoutGlobalScope('company')->latest()->first();
        $token = Session::get('token_siat');
        if (!$token) {
            $token = $this->getToken();
        }
        $bearer = 'Bearer ' . $token;
        $host = $pos_setting->url_operaciones;
        $path = '/documento.ajuste/anula.nota.ajuste';
        $modo_centralizado = !empty($pos_setting->cufd_centralizado);

        Log::info("anularNotaDebitoCredito - CustomerSale ID: " . $customerSale->id . " - CUF: " . $customerSale->cuf . " - Motivo: " . $motivo . " - Centralizado: " . ($modo_centralizado ? 'SI' : 'NO') . " - Endpoint: " . $host . $path);

        $codigo_cufd_val = "";
        $codigo_cuis_val = "";

        if (!$modo_centralizado) {
            $data_p_venta = SiatPuntoVenta::where([
                'sucursal' => $customerSale->sucursal,
                'codigo_punto_venta' => $customerSale->codigo_punto_venta
            ])->first() ?? SiatPuntoVenta::withoutGlobalScope('company')->where([
                'sucursal' => $customerSale->sucursal,
                'codigo_punto_venta' => $customerSale->codigo_punto_venta
            ])->first();

            if ($data_p_venta) {
                $codigo_cuis_val = $data_p_venta->codigo_cuis ?? "";
                if (method_exists($this, 'asegurarCufdVigente')) { $this->asegurarCufdVigente($data_p_venta); }
                $data_siat_cufd = SiatCufd::where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->where('estado', true)
                    ->orderBy('fecha_registro', 'desc')
                    ->first() ?? SiatCufd::withoutGlobalScope('company')
                    ->where('sucursal', $data_p_venta->sucursal)
                    ->where('codigo_punto_venta', $data_p_venta->codigo_punto_venta)
                    ->where('estado', true)
                    ->orderBy('fecha_registro', 'desc')
                    ->first();

                if ($data_siat_cufd) {
                    $codigo_cufd_val = $data_siat_cufd->codigo_cufd;
                }
            }

            // Fallback al cufd guardado en la venta si no hay CUFD local activo
            if (empty($codigo_cufd_val) && !empty($customerSale->codigo_cufd)) {
                $codigo_cufd_val = $customerSale->codigo_cufd;
            }
        }

        $data_body = [
            "codigoDocumento" => 24,
            "codigoPuntoVenta" => (int) ($customerSale->codigo_punto_venta ?? 0),
            "cuf" => (string) $customerSale->cuf,
            "cufd" => $codigo_cufd_val,
            "cuis" => $codigo_cuis_val,
            "motivo" => (int) $motivo,
            "nit" => $pos_setting->nit_emisor,
            "sucursal" => (int) ($customerSale->sucursal ?? 0)
        ];

        Log::info("anularNotaDebitoCredito - URL => " . $host . $path);
        Log::info("anularNotaDebitoCredito - Body => " . json_encode($data_body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            $response = Http::withHeaders([
                'Authorization' => $bearer,
            ])->post($host . $path, $data_body);
        } catch (\Exception $e) {
            Log::error("anularNotaDebitoCredito - ERROR DE CONEXIÓN CON SERVIDOR SIAT: " . $e->getMessage());
            return array('mensaje' => 'Error de conexión: ' . $e->getMessage(), 'status' => false);
        }

        $http_status = $response->status();
        Log::info("anularNotaDebitoCredito - HTTP Status => " . $http_status);
        Log::info("anularNotaDebitoCredito - Response => " . $response->body());

        $respuesta = array();
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('data' => $data, 'status' => true);
            Log::info("anularNotaDebitoCredito - ANULADO OK - CUF: " . $customerSale->cuf . " - respuesta => " . json_encode($data, JSON_UNESCAPED_UNICODE));
        } else {
            $error = $response->json();
            $titulo_error = $error['status'] ?? $http_status;
            if ($titulo_error == 500) {
                $msj = 'Error interno del servidor. ';
                $respuesta = array('mensaje' => $msj, 'status' => false);
            } elseif ($titulo_error == 400) {
                if (isset($error['mensajesRecepcion'])) {
                    $mensajes_error = $error['mensajesRecepcion'];
                    Log::warning("anularNotaDebitoCredito - mensajes de Error => " . json_encode($mensajes_error, JSON_UNESCAPED_UNICODE));
                    $descripcion = "";
                    foreach ($mensajes_error as $mensaje) {
                        $descripcion .= " Código: " . $mensaje['codigo'] . " - Descripción: " . $mensaje['descripcion'];
                    }
                    $msj = $descripcion;
                } else {
                    $mensajes_error = $error['title'] ?? 'Error desconocido';
                    Log::warning("anularNotaDebitoCredito - mensajes de Error => " . json_encode($mensajes_error, JSON_UNESCAPED_UNICODE));
                    $msj = 'Problemas de conexión Siat, la nota de crédito/débito no ha sido anulada. Error: ' . $titulo_error . " - " . $mensajes_error;
                }
                $respuesta = array('mensaje' => $msj, 'status' => false);
            } else {
                $msj = 'Error desconocido al anular la nota de crédito/débito (HTTP ' . $titulo_error . ').';
                $respuesta = array('mensaje' => $msj, 'status' => false);
            }

            Log::error("anularNotaDebitoCredito - FALLÓ ANULACIÓN - CUF: " . $customerSale->cuf . " - " . ($respuesta['mensaje'] ?? 'Error desconocido'));
        }

        return $respuesta;
    }

    public function solititudActualizacionCodigoExcepcion($data_control, $cadena_nros_facturas)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_operaciones;
        $path = '/factura.venta/actualizaexcepcionnit';

        // query o body
        $query = [
            'documentoSector' => $data_control->codigo_documento_sector,
            'nit' => $pos_setting->nit_emisor,

            'sucursal' => $data_control->sucursal,
            'puntoVenta' => $data_control->codigo_punto_venta,

            'cufs' => $cadena_nros_facturas
        ];

        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        Log::info("Función solititudActualizacionCodigoExcepcion, el endpoint es => " . $host . $path, $query);
    }



    public function busquedaDocumentoSector($modalidad, $ambiente)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/documentosector/v1/certificadospormodalidad?';
        // query
        $query = 'modalidad=' . $modalidad;
        $query .= '&ambiente=' . $ambiente;


        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);

        Log::info("busquedaDocumentoSector => " . $host . $path . $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('data' => $data['ENTITY'], 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, busquedaDocumentoSector => ');
            log::warning($error);
        }

        return $respuesta;
    }



    public function saveAutorizacionFacturacion($data)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/autorizacion/v1';
        $fecha_actual = Carbon::now();
        $user = Auth::user()->name;

        foreach ($data['documentosSector'] as $key => $value) {
            $data_documentos[$key] = array(
                "ambiente" => $data['tipoAmbiente'],
                "modalidad" => $data['tipoModalidad'],
                "codigo_sin" => $value,
            );
        }


        // query o body
        $query = [
            'tipo_modalidad' => $data['tipoModalidad'],
            'ambiente' => $data['tipoAmbiente'],

            'nitEmpresa' => $data['nitEmpresa'],
            'fechaSolicitud' => $data['fechaSolicitud'],
            'tipo_sistema' => $data['tipoSistema'],
            'codigo_sistema' => $data['codigoSistema'],
            'token' => $data['token'],
            'fecha_vencimiento_token' => $data['fechaVencimientoToken'],
            'documentos' => $data_documentos,
            'fechaAlta' => $fecha_actual->format('Y-m-d H:i:s'),
            'usuarioAlta' => $user,
            'estado' => $data['estado'],
        ];


        Log::info("saveAutorizacionFacturacion => " . $host . $path, $query);
        // return;
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, saveAutorizacionFacturacion => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function listaAutorizacionFacturacion()
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/autorizacion/v1/autorizaciones/nit/?';
        // query
        $query = 'nit=' . $pos_setting->nit_emisor;


        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);

        Log::info("listaAutorizacionFacturacion => " . $host . $path . $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('data' => $data['ENTITIES'], 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, listaAutorizacionFacturacion => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function obtenerAutorizacionFacturacionxID($id)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/autorizacion/v1?';
        // query
        $query = 'id=' . $id;


        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->get($host . $path . $query);

        Log::info("obtenerAutorizacionFacturacionxID => " . $host . $path . $query);
        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('data' => $data['ENTITY'], 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, obtenerAutorizacionFacturacionxID => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function updateAutorizacionFacturacion($data, $id)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/autorizacion/v1?id=' . $id;

        $fecha_actual = Carbon::now();
        $user = Auth::user()->name;

        foreach ($data['documentosSector'] as $key => $value) {
            $data_documentos[$key] = array(
                "ambiente" => $data['tipoAmbiente'],
                "modalidad" => $data['tipoModalidad'],
                "codigo_sin" => $value,
            );
        }


        // query o body
        $query = [
            'tipo_modalidad' => $data['tipoModalidad'],
            'ambiente' => $data['tipoAmbiente'],

            'nitEmpresa' => $data['nitEmpresa'],
            'fechaSolicitud' => $data['fechaSolicitud'],
            'tipo_sistema' => $data['tipoSistema'],
            'codigo_sistema' => $data['codigoSistema'],
            'token' => $data['token'],
            'fecha_vencimiento_token' => $data['fechaVencimientoToken'],
            'documentos' => $data_documentos,
            'fechaModificacion' => $fecha_actual->format('Y-m-d H:i:s'),
            'usuarioModificacion' => $user,
            'estado' => $data['estado'],
        ];


        Log::info("updateAutorizacionFacturacion => " . $host . $path, $query);
        // return;
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->put($host . $path, $query);

        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, updateAutorizacionFacturacion => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function activarAutorizacionFacturacion($id)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/autorizacion/v1/activar?';
        // query
        $query = 'nit=' . $pos_setting->nit_emisor;
        $query .= '&idautorizacion=' . $id;



        Log::info("activarAutorizacionFacturacion => " . $host . $path . $query);
        // return;
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->put($host . $path . $query);

        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false);
            }
            log::warning('Error! archivo SiatTrait, activarAutorizacionFacturacion => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function reporteFacturasPDF($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/libroventas/pdf';
        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursal'],
            'documento' => $dataFilter['documento'],
            'gestion' => $dataFilter['gestion'],
            'mes' => $dataFilter['mes'],
            'consolidado' => true
        ];
        Log::info("reporteFacturasPDF => " . $host . $path, $query);
        $response = Http::withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        $respuesta = [];
        if ($response->successful()) {
            $data = $response->json();
            $respuesta = array('pdf' => $data, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false, 'pdf' => null,);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'pdf' => null,);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            } else {
                $respuesta = array('mensaje' => "Error de servicio no encontrado o servidor", 'status' => false, 'pdf' => null,);
            }
            log::warning('Error! archivo SiatTrait, reporteFacturasPDF => ');
            log::warning($error);
        }

        return $respuesta;
    }

    public function reporteFacturasExcel($dataFilter)
    {
        $pos_setting = PosSetting::latest()->first();
        $bearer = 'Bearer ' . Session::get('token_siat');
        $host = $pos_setting->url_optimo;
        $path = '/facturacion/v1/libroventas/excel';
        $tempName = tempnam(sys_get_temp_dir(), 'response') . '.xlsx';

        // query o body
        $query = [
            'nit' => $pos_setting->nit_emisor,
            'sucursal' => $dataFilter['sucursalFiltroR'],
            'documento' => $dataFilter['documentoSectorFiltroR'],
            'gestion' => $dataFilter['anioFiltroR'],
            'mes' => $dataFilter['mesFiltroR'],
            'consolidado' => true
        ];
        Log::info("reporteFacturasExcel => " . $host . $path, $query);
        $response = Http::sink($tempName)->withHeaders([
            'Authorization' => $bearer,
        ])->post($host . $path, $query);

        $respuesta = [];
        if ($response->successful()) {
            $headers = $response->headers();
            $nameFile = $headers['Content-Disposition'][0];
            log::info("header excel: " . json_encode($headers));
            return array('file' => $tempName, 'name' => $nameFile, 'status' => true);
        } else {
            $error = $response->json();
            $titulo_error = $error['status'];
            if ($titulo_error == 500) {
                $respuesta = array('mensaje' => 'Error interno del servidor. ', 'status' => false, 'file' => null,);
            } elseif ($titulo_error == 400) {
                $mensajes_error = $error['title'];
                $respuesta = array('mensaje' => $mensajes_error, 'status' => false, 'file' => null,);
            } elseif ($titulo_error == 404) {
                $respuesta = array('mensaje' => "Servicio no encontrado, contacte con soporte!", 'status' => false, 'factura' => array(),);
            } else {
                $respuesta = array('mensaje' => "Error de servicio no encontrado o servidor", 'status' => false, 'file' => null,);
            }
            log::warning('Error! archivo SiatTrait, reporteFacturasExcel => ');
            log::warning($error);
            Session::flash('not_permitted', $respuesta['mensaje']);
            return $respuesta;
        }
    }


    function formatoImpresion(int $nro_impresion)
    {
        switch ($nro_impresion) {
            case '1':
                $tipo_impresion = "rollo";
                break;
            case '2':
                $tipo_impresion = "rollo";
                break;
            case '3':
                $tipo_impresion = "media_carta";
                break;
            case '4':
                $tipo_impresion = "media_carta";
                break;
            case '5':
                $tipo_impresion = "media_carta";
                break;
            case '6':
                $tipo_impresion = "EPSAS_01";
                break;
            case '7':
                $tipo_impresion = "media_carta";
                break;
            case '8':
                $tipo_impresion = "MOLE";
                break;
            default:
                $tipo_impresion = "media_carta";
                break;
        }
        return $tipo_impresion;
    }

    /**
     * Funcion para resetear contadores de punto venta
     * aplica reseteo si el año de updated_at es diferente al actual
     * @return void
     */
    public function verificaGestionPV()
    {
        DB::select('CALL check_year_resetcount_pv()');
    }
}

