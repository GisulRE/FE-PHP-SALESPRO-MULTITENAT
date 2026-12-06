<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class PosSetting extends Model
{
    protected $table = 'pos_setting';
    protected $fillable = [
        "customer_id",
        "warehouse_id",
        "biller_id",
        "product_number",
        "stripe_public_key",
        "stripe_secret_key",
        "keybord_active",
        "t_c",
        "print",
        "type_print",
        "date_sell",
        "print_order",
        "print_presale",
        "hour_resetshift",
        "facturacion_id",
        "codigo_emision",
        "tipo_moneda_siat",
        "nit_emisor",
        "razon_social_emisor",
        "direccion_emisor",
        "user_siat",
        "pass_siat",
        "url_siat",
        "url_operaciones",
        "url_optimo",
        "url_cobranza",
        "cant_max_contingencia",
        "cant_max_masiva",
        "quotation_printer",
        "customer_sucursal",
        "user_category",
        "cant_decimal",
        "cufd_centralizado",
        "url_whatsapp",
        "whatsapp_session_id",
        "whatsapp_session_last_started_at",
        "whatsapp_access_token",
        "whatsapp_refresh_token",
        "require_transfer_authorization",
        "company_id",
        "hora_inicio_atencion",
        "hora_fin_atencion",
        "intervalo_reserva_minutos",
        "keybord_presale",
        "auto_fill_amount",
        "cost_method",
        "cost_average_days"
    ];

    protected static function boot()
    {
        parent::boot();

        $table = (new static)->getTable();
        if (true) {
            static::addGlobalScope('company', function (Builder $builder) {
                if (auth()->check()) {
                    $builder->where('company_id', auth()->user()->company_id);
                }
            });

            static::creating(function ($model) {
                if (auth()->check() && empty($model->company_id)) {
                    $model->company_id = auth()->user()->company_id;
                }
            });
        }
    }
}