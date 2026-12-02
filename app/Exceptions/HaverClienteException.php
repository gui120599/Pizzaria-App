<?php

namespace App\Exceptions;

use RuntimeException;

/** Regra de negócio do EM HAVER recusada (saldo insuficiente, excedente inexistente, sem permissão...). */
class HaverClienteException extends RuntimeException {}
