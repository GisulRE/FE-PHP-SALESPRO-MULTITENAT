{{-- Caja de pago: GiftCard --}}
<div class="col-md-12 mt-1" id="MP_giftCard">
    <input type="hidden" name="tarjeta_regalo_hidden_id">
    {{-- monto que tiene gift --}}
    <input type="hidden" name="saldo_gift_card">
    {{-- monto que pagará con la gift --}}
    <input type="hidden" name="balance_gift_card" value="0">
    <div class="form-group mb-2" id="monto_gift_card_wrapper">
        <label>Monto Gift Card (Bs) *</label>
        <input type="number" id="montoGiftCardInput" name="monto_gift_card"
            class="form-control payment-list-input" step="0.01" min="0" value="0.00"
            oninput="syncMontoGiftCardInput()" onchange="syncMontoGiftCardInput()"
            onclick="this.select()" onfocus="this.select()">
        <small id="gift_card_validation_msg" class="text-danger d-none"></small>
    </div>
    <label>Tarjeta de regalo (Opcional)</label>
    <select name="tarjeta_regalo_hidden" class="form-control selectpicker" data-live-search="true" data-live-search-style="contains" title="Seleccionar tarjeta de regalo...">
    </select>
    <div class="input-group-append datos_visual_giftcard">
        <div class="form-check form-check-inline">
            <button type="button" class="btn btn-link btn-sm" onclick="editarMontoGiftCard();"><i class="dripicons-document-edit"></i></button>
            <span class="badge badge-pill badge-info badge-credito"></span>
        </div>
        <div class="form-check form-check-inline">
            <span class="badge badge-pill badge-secondary badge-debito"></span>
        </div>
        <div class="form-check form-check-inline">
            <span class="badge badge-pill badge-light badge-saldo-total"></span>
        </div>
    </div>
</div>

<script>
    $("#MP_giftCard").hide();
    $("#montoGiftCardInput").prop("disabled", true);
    $('.datos_visual_giftcard').hide();

    function syncMontoGiftCardInput() {
        var val = parseFloat($('#montoGiftCardInput').val());
        if (isNaN(val) || val < 0) {
            val = 0;
        }
        $('#add-payment input[name="balance_gift_card"]').val(val.toFixed(2));
        if (typeof ValidacionMetodoPago === 'function') {
            ValidacionMetodoPago();
        }
    }

    // gift card para pago único o combinado
    function giftCard() {
        $("#MP_giftCard").show();
        $("#montoGiftCardInput").prop("disabled", false);
        $('.datos_visual_giftcard').hide();

        var currentVal = parseFloat($('#montoGiftCardInput').val()) || 0;
        var hasOtherInputs = $("#html_montos_metodos_de_pago").find("input.payment-list-input").not("#montoCambio").length > 0;
        if (currentVal <= 0 && !hasOtherInputs && typeof getMontoInicialAutoFill === 'function') {
            var autoVal = parseFloat(getMontoInicialAutoFill()) || 0;
            if (autoVal > 0) {
                $('#montoGiftCardInput').val(autoVal.toFixed(2));
                $('#add-payment input[name="balance_gift_card"]').val(autoVal.toFixed(2));
            }
        }

        var id_c = $("#customer_id").val();
        if (!id_c) return;
        $.ajax({
            url: '{{ url("sales/get_gift_card") }}/' + id_c,
            type: "GET",
            dataType: "json",
            success: function(data) {
                var $gcSelect = $('#add-payment select[name="tarjeta_regalo_hidden"]');
                $gcSelect.empty();
                if (Array.isArray(data) && data.length > 0) {
                    $.each(data, function(index, item) {
                        var amt = parseFloat(item.amount) || 0;
                        var exp = parseFloat(item.expense) || 0;
                        var saldo = Math.max(0, amt - exp);
                        gift_card_amount[item.id] = amt;
                        gift_card_expense[item.id] = exp;
                        $gcSelect.append('<option value="' + item.id + '">' + item.card_no + ' (Saldo: ' + saldo.toFixed(2) + ')</option>');
                    });
                    if (data.length === 1) {
                        var onlyCard = data[0];
                        var onlySaldo = Math.max(0, (parseFloat(onlyCard.amount) || 0) - (parseFloat(onlyCard.expense) || 0));
                        $gcSelect.val(onlyCard.id);
                        $('#add-payment input[name="tarjeta_regalo_hidden_id"]').val(onlyCard.id);
                        $('#add-payment input[name="saldo_gift_card"]').val(onlySaldo.toFixed(2));
                        var montoActualGc = parseFloat($('#montoGiftCardInput').val()) || 0;
                        if (montoActualGc > onlySaldo) {
                            montoActualGc = onlySaldo;
                            $('#montoGiftCardInput').val(montoActualGc.toFixed(2));
                            $('#add-payment input[name="balance_gift_card"]').val(montoActualGc.toFixed(2));
                        }
                        $('.badge-credito').text('Crédito: ' + onlySaldo.toFixed(2));
                        $('.badge-debito').text('Débito: ' + montoActualGc.toFixed(2));
                        $('.badge-saldo-total').text('Saldo total: ' + Math.max(0, onlySaldo - montoActualGc).toFixed(2));
                        $('.datos_visual_giftcard').show();
                    }
                }
                $gcSelect.selectpicker('refresh');
                if (typeof ValidacionMetodoPago === 'function') {
                    ValidacionMetodoPago();
                }
            }
        });
    }

    $('#add-payment select[name="tarjeta_regalo_hidden"]').on("change", function() {
        var cardId = $(this).val();
        if (!cardId) return;
        var balance = (parseFloat(gift_card_amount[cardId]) || 0) - (parseFloat(gift_card_expense[cardId]) || 0);
        $('#add-payment input[name="tarjeta_regalo_hidden_id"]').val(cardId);
        $('#add-payment input[name="saldo_gift_card"]').val(balance);

        var paidAmount = parseFloat($('input[name="paid_amount"]').val()) || 0;
        if (paidAmount > balance) {
            mostrarSwal(balance, 'La cantidad excede el saldo de la tarjeta!', 0, balance);
        } else {
            mostrarSwal(balance, 'Saldo de la tarjeta suficiente!', paidAmount, paidAmount);
        }
    });

    // Código que permite a sweetAlert editar el monto de la tarjeta de regalo
    $('#add-payment').on('shown.bs.modal', function() {
        $(document).off('focusin.modal');
    });

    // Alerta visual de la Tarjeta de Regalo, en pago combinado.
    function mostrarSwal(balance, title, monto_a_pagar, montoSeleccionado) {
        var inputValue = balance;
        var setSeleccionado = montoSeleccionado;
        if (monto_a_pagar > 0) {
            inputValue = monto_a_pagar;
        }

        Swal.fire({
            icon: 'info',
            timerProgressBar: true,
            title: title,
            inputLabel: 'Saldo de la tarjeta de regalo: ' + parseFloat(balance).toFixed(2) + ' BS',
            input: 'number',
            inputValue: setSeleccionado,
            inputAttributes: {
                min: 0.01,
                max: inputValue,
                step: 0.01
            },
            inputValidator: (value) => {
                var numVal = parseFloat(value);
                if (isNaN(numVal) || numVal < 0) {
                    return 'La cantidad ingresada no tiene sentido';
                }
                if (numVal == 0) {
                    return 'Valor mínimo aceptado es 0.01';
                }
                if (numVal > inputValue) {
                    return 'La cantidad ingresada supera el saldo de la tarjeta de regalo.';
                }
            },
        }).then((result) => {
            if (result.isConfirmed) {
                var inputNumber = Swal.getInput();
                var valorSeleccionado = inputNumber.value;
                resolverBalanceGiftCard(valorSeleccionado);
            }
        });
    }

    function resolverBalanceGiftCard(inputValue) {
        var setBalanceNum = parseFloat(inputValue) || 0;
        var setBalance = setBalanceNum.toFixed(2);

        var saldo_gift_card = parseFloat($('#add-payment input[name="saldo_gift_card"]').val()) || 0;
        var saldo_total = saldo_gift_card - setBalanceNum;
        $('.badge-credito').text('Crédito: ' + saldo_gift_card.toFixed(2));
        $('.badge-debito').text('Débito: ' + setBalance);
        $('.badge-saldo-total').text('Saldo total: ' + saldo_total.toFixed(2));
        $('.datos_visual_giftcard').show();

        $('#montoGiftCardInput').val(setBalance);
        $('#add-payment input[name="balance_gift_card"]').val(setBalance);
        if (typeof ValidacionMetodoPago === 'function') {
            ValidacionMetodoPago();
        }
    }

    function editarMontoGiftCard() {
        var totalbs = parseFloat($("#grand-total").text().replace(/,/g, '')) || 0;
        var balance = parseFloat($('#add-payment input[name="saldo_gift_card"]').val()) || 0;
        var montoSeleccionado = $('#add-payment input[name="balance_gift_card"]').val();

        if (totalbs > balance) {
            mostrarSwal(balance, 'La cantidad excede el saldo de la tarjeta!', 0, montoSeleccionado);
        } else {
            mostrarSwal(balance, 'Saldo de la tarjeta suficiente!', totalbs, montoSeleccionado);
        }
    }
</script>
