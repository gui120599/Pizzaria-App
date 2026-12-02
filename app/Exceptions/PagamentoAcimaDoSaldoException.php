<?php

namespace App\Exceptions;

use RuntimeException;

/** Pagamento manual que passaria do que a venda ainda deve (já pago + o que aguarda na maquininha). */
class PagamentoAcimaDoSaldoException extends RuntimeException {}
