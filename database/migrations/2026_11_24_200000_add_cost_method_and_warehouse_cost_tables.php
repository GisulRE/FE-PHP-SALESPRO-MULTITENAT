<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCostMethodAndWarehouseCostTables extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('pos_setting')) {
            Schema::table('pos_setting', function (Blueprint $table) {
                if (!Schema::hasColumn('pos_setting', 'cost_method')) {
                    $table->tinyInteger('cost_method')->default(0)->comment('0: Ultima Compra, 1: Costo Promedio Ponderado');
                }
                if (!Schema::hasColumn('pos_setting', 'cost_average_days')) {
                    $table->integer('cost_average_days')->default(30)->comment('Dias por defecto para promedio ponderado');
                }
            });
        }

        if (Schema::hasTable('product_warehouse')) {
            Schema::table('product_warehouse', function (Blueprint $table) {
                if (!Schema::hasColumn('product_warehouse', 'cost')) {
                    $table->double('cost', 15, 4)->nullable()->comment('Costo unitario por almacen a 4 decimales');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('pos_setting')) {
            Schema::table('pos_setting', function (Blueprint $table) {
                if (Schema::hasColumn('pos_setting', 'cost_method')) {
                    $table->dropColumn('cost_method');
                }
                if (Schema::hasColumn('pos_setting', 'cost_average_days')) {
                    $table->dropColumn('cost_average_days');
                }
            });
        }

        if (Schema::hasTable('product_warehouse')) {
            Schema::table('product_warehouse', function (Blueprint $table) {
                if (Schema::hasColumn('product_warehouse', 'cost')) {
                    $table->dropColumn('cost');
                }
            });
        }
    }
}
