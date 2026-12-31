<?php

namespace App\Mcp\Tools;

use App\Modules\Accounting\Services\ClosePeriod;
use App\Modules\Shared\Books\CurrentBook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[Name('cerrar_periodo')]
#[Description('Ejecuta (o previsualiza) el cierre contable de ejercicio hasta una fecha: refunde ingresos y gastos contra una cuenta patrimonial (por defecto 3.2 Resultados acumulados) mediante un asiento de cierre y bloquea fechas hasta ese día.')]
#[IsDestructive]
class CerrarPeriodo extends AccountingTool
{
    public function handle(Request $request, ClosePeriod $closer): Response|ResponseFactory
    {
        $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'cuenta_resultados' => ['nullable', 'string', 'max:50'],
            'solo_previsualizar' => ['nullable', 'boolean'],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->attempt(function () use ($request, $closer) {
            if (! CurrentBook::get()->isOwnedBy(auth()->user())) {
                throw new RuntimeException('Solo el dueño de la contabilidad puede cerrar períodos.');
            }

            $equityAccountId = $request->get('cuenta_resultados') !== null
                ? $this->findAccount($request->get('cuenta_resultados'), 'cuenta_resultados')->id
                : null;

            $fecha = $request->string('fecha')->toString();

            if ($request->boolean('solo_previsualizar', false)) {
                $preview = $closer->preview(CurrentBook::id(), $fecha, $equityAccountId);

                return $this->respond([
                    'previsualizacion' => true,
                    'fecha_cierre' => $preview['closing_date'],
                    'cuenta_resultados' => $preview['equity_account'],
                    'cuentas_a_refundir' => $preview['closed_accounts_count'],
                    'ingresos' => $preview['total_income'],
                    'gastos' => $preview['total_expense'],
                    'resultado_neto' => $preview['net_result'],
                    'eventos_sin_contabilizar' => $preview['pending_executions'],
                    'periodo_cerrado_hasta_actual' => $preview['already_closed_until'],
                    'lineas' => array_map(fn (array $line): array => [
                        'cuenta' => $line['account']->code,
                        'nombre' => $line['account']->name,
                        'lado' => $line['side']->value,
                        'monto' => $line['amount'],
                        'memo' => $line['memo'],
                    ], $preview['lines']),
                ]);
            }

            $result = $closer->close(
                bookId: CurrentBook::id(),
                closingDate: $fecha,
                equityAccountId: $equityAccountId,
                description: $request->get('descripcion'),
            );

            $entry = $result['entry']?->fresh(['lines.account', 'execution.operationType', 'reverses']);

            return $this->respond([
                'mensaje' => $entry !== null
                    ? "Cierre de ejercicio ejecutado hasta {$result['closed_until']} (asiento #{$entry->number})."
                    : "Período cerrado hasta {$result['closed_until']} (sin saldos de resultado por refundir).",
                'periodo_cerrado_hasta' => $result['closed_until'],
                'cuenta_resultados' => $result['equity_account'],
                'cuentas_refundidas' => $result['closed_accounts_count'],
                'resultado_neto' => $result['net_result'],
                'asiento' => $entry !== null ? $this->entryData($entry) : null,
            ]);
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'fecha' => $schema->string()->description('Fecha de cierre AAAA-MM-DD (inclusive).')->required(),
            'cuenta_resultados' => $schema->string()->description('Código o id de la cuenta patrimonial destino (por defecto 3.2 Resultados acumulados).'),
            'solo_previsualizar' => $schema->boolean()->description('Si es true, devuelve la previsualización sin registrar ni cerrar el período.'),
            'descripcion' => $schema->string()->description('Descripción opcional para el asiento de cierre.'),
        ];
    }
}
