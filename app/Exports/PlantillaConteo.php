<?php

declare(strict_types=1);

namespace App\Exports;

use App\Domain\Inventario\ConteoDeInventario;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithFreezePane;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * La plantilla de conteo de una bodega (Inventario → Kárdex → Descargar
 * plantilla; ConteoDeInventario::plantilla()): un renglón por caja de cada
 * producto (A ID, B Código, C Producto, D Proveedor, E Caja, F Sistema
 * (cajas), G Cajas, H Sistema (UN), I Unidades; con ISV: J Costo caja,
 * K Nuevo costo caja, L Precio caja, M Nuevo precio caja, N Costo UN,
 * O Nuevo costo UN, P Precio UN, Q Nuevo precio UN). Lo que se llena (G,
 * I, K, M, O y Q) va en amarillo; lo que no aplica (lo de la caja de un
 * producto que no viene en caja; las unidades, su costo y su precio en el
 * segundo renglón de uno con dos cajas), en gris.
 *
 * Los ceros del sistema salen como 0 (WithStrictNullComparison: sin eso el
 * paquete los toma por vacíos y la celda queda en blanco). Al bajar quedan
 * fijos los títulos, y al ir a la derecha el ID, el código y el producto.
 * El código y la caja se quedan como texto. Impresa (para contar a mano)
 * sale acostada, a lo ancho, con las líneas de la tabla y los títulos en
 * cada página.
 */
final class PlantillaConteo extends DefaultValueBinder implements FromArray, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithFreezePane, WithStrictNullComparison, WithStyles, WithTitle
{
    private const AMARILLO = 'FFFFF7D1';

    private const GRIS = 'FFE5E7EB';

    private const LINEA = 'FFD1D5DB';

    /**
     * @param list<string> $encabezado líneas de arriba (la primera es el título; la segunda, la bodega)
     * @param list<array{0: int, 1: string, 2: string, 3: string, 4: string|null, 5: int|null, 6: null, 7: int|null, 8: null, 9: float|null, 10: null, 11: float|null, 12: null, 13: float|null, 14: null, 15: float|null, 16: null}> $filas
     */
    public function __construct(
        private readonly array $encabezado,
        private readonly array $filas,
    ) {}

    /**
     * @return list<list<string|int|float|null>>
     */
    public function array(): array
    {
        return [
            ...array_map(fn (string $linea): array => [$linea], $this->encabezado),
            // Fila en blanco: [null] y no [] (una fila vacía se la salta el paquete).
            [null],
            ConteoDeInventario::titulos(),
            ...array_map(array_values(...), $this->filas),
        ];
    }

    public function title(): string
    {
        return 'Conteo';
    }

    public function freezePane(): string
    {
        return 'D'.($this->filaTitulos() + 1);
    }

    /**
     * El ID sin separador de miles; costos y precios con dos decimales.
     *
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $desde = $this->filaTitulos() + 1;
        $hasta = max($desde, $this->ultimaFila());

        return ["A{$desde}:A{$hasta}" => '0', "J{$desde}:Q{$hasta}" => '#,##0.00'];
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        return ['A' => 8, 'B' => 16, 'C' => 42, 'D' => 14, 'E' => 8, 'F' => 15, 'G' => 10, 'H' => 13, 'I' => 11, 'J' => 12, 'K' => 12, 'L' => 12, 'M' => 12, 'N' => 12, 'O' => 12, 'P' => 12, 'Q' => 12];
    }

    /**
     * Títulos marcados; lo que se llena en amarillo y lo que no aplica en
     * gris. Para imprimir: acostada, a lo ancho.
     *
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $titulos = $this->filaTitulos();
        $desde = $titulos + 1;
        $hasta = $this->ultimaFila();

        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($titulos, $titulos);
        $sheet->getStyle("A{$titulos}:Q{$hasta}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(self::LINEA);
        $sheet->getStyle("E{$titulos}:I{$hasta}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("J{$titulos}:Q{$titulos}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

        if ($this->filas !== []) {
            foreach (["G{$desde}:G{$hasta}", "I{$desde}:I{$hasta}", "K{$desde}:K{$hasta}", "M{$desde}:M{$hasta}", "O{$desde}:O{$hasta}", "Q{$desde}:Q{$hasta}"] as $rango) {
                $this->pintar($sheet, $rango, self::AMARILLO);
            }

            foreach ($this->filas as $i => $fila) {
                $numero = $desde + $i;

                if ($fila[4] === null) {
                    $this->pintar($sheet, "E{$numero}:G{$numero}", self::GRIS);
                }

                if ($fila[7] === null) {
                    $this->pintar($sheet, "H{$numero}:I{$numero}", self::GRIS);
                }

                if ($fila[9] === null) {
                    $this->pintar($sheet, "J{$numero}:M{$numero}", self::GRIS);
                }

                if ($fila[13] === null) {
                    $this->pintar($sheet, "N{$numero}:Q{$numero}", self::GRIS);
                }
            }
        }

        return [
            1        => ['font' => ['bold' => true, 'size' => 14]],
            $titulos => [
                'font'    => ['bold' => true],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::GRIS]],
                'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
            ],
        ];
    }

    /**
     * El código y la caja quedan como texto aunque parezcan número.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (in_array($cell->getColumn(), ['B', 'E'], true) && is_string($value) && $cell->getRow() > $this->filaTitulos()) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    private function pintar(Worksheet $sheet, string $rango, string $color): void
    {
        $sheet->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color);
    }

    /**
     * Fila de los títulos de la tabla: después del encabezado y una en blanco.
     */
    private function filaTitulos(): int
    {
        return count($this->encabezado) + 2;
    }

    /**
     * La última fila de la tabla (la de los títulos si no hay productos).
     */
    private function ultimaFila(): int
    {
        return $this->filaTitulos() + count($this->filas);
    }
}
