<script>

    // si el usuario cierra el modal al facturar, se debe mover a panel de montos
    function mostrarPanelMontosModal() {
        if ($("input[name='bandera_factura_hidden']").val() == 1) {
            $('#myTab a[href="#primerTab"]').tab('show');
        }
    }

    function refrescarMontos() {
        $('input[name="paying_amount"]').val('0.00');
        $('input[name="paying_amount_us"]').val('0.00');
        $("#change").text('0.00');
    }

    function hideDatosInputTexto() {
        if (window.desactivarPagoMultiple) {
            window.desactivarPagoMultiple();
        }
        $("#html_montos_metodos_de_pago").empty();
        $("#monto_total_pagado").val('0.00');

        $("#MP_tarjeta").hide();
        $('input[name="number_card"]').val("").prop("disabled", true).prop("required", false);
        $('.badge-card').text('');

        $("#MP_cheque").hide();
        $('input[name="cheque_no"]').val("");

        $("#MP_giftCard").hide();
        $("#montoGiftCardInput").val("0.00").prop("disabled", true).removeClass("is-valid is-invalid");
        $("#gift_card_validation_msg").text("").addClass("d-none");
        $('#add-payment input[name="balance_gift_card"]').val(0);
        $('#add-payment input[name="saldo_gift_card"]').val('');
        $('#add-payment input[name="tarjeta_regalo_hidden_id"]').val('');
        $('.datos_visual_giftcard').hide();

        $(".qrsimple").hide();

        $('.selectpicker').selectpicker('refresh');
    }
</script>
