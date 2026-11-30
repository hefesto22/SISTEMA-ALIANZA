<?php

declare(strict_types=1);

namespace App\Exports;

use App\Domain\Inventario\ConteoDeInventario;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithFreezePane;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * La plantilla de conteo de una bodega (Inventario → Kárdex → Descargar
 * plantilla; ConteoDeInventario::plantilla()): un renglón por producto con
 * lo que dice el sistema, la caja en que viene y, para llenar, «Cajas»
 * (las cerradas) y «Unidades» (las sueltas). Lo que se llena va en
 * amarillo; si un producto no trae esa caja, la celda va en gris.
 *
 * Al bajar quedan fijos los títulos, y al ir a la derecha el ID, el código
 * y el producto. El código se queda como texto (sin perder ceros). Impresa
 * (para contar a mano) sale acostada, a lo ancho de la hoja, con las
 * líneas de la tabla y los títulos en cada página.
 */
final class PlantillaConteo extends DefaultValueBinder implements FromArray, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithFreezePane, WithStyles, WithTitle
{
    private const AMARILLO = 'FFFFF7D1';

    private const GRIS = 'FFE5E7EB';

    private const LINEA = 'FFD1D5DB';

    /** @var list<string> */
    private readonly array $titulos;

    /**
     * @param list<string> $encabezado líneas de arriba (la primera es el título; la segunda, la bodega)
     * @param array{cajas: int, filas: list<list<string|int|null>>} $plantilla
     */
    public function __construct(
        private readonly array $encabezado,
        private readonly array $plantilla,
    ) {
        $this->titulos = ConteoDeInventario::titulos($plantilla['cajas']);
    }

    /**
     * @return list<list<string|int|null>>
     */
    public function array(): array
    {
        return [
            ...array_map(fn (string $linea): array => [$linea], $this->encabezado),
            // Fila en blanco: [null] y no [] (una fila vacía se la salta el paquete).
            [null],
            $this->titulos,
            ...$this->plantilla['filas'],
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
     * El ID sin separador de miles.
     *
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $desde = $this->filaTitulos() + 1;
        $hasta = max($desde, $this->filaTitulos() + count($this->plantilla['filas']));

        return ["A{$desde}:A{$hasta}" => '0'];
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        $anchos = ['A' => 8, 'B' => 16, 'C' => 42, 'D' => 14, 'E' => 20];

        for ($k = 0; $k < $this->plantilla['cajas']; $k++) {
            $anchos[Coordinate::stringFromColumnIndex(6 + 2 * $k)] = 9;
            $anchos[Coordinate::stringFromColumnIndex(7 + 2 * $k)] = 10;
        }

        $anchos[Coordinate::stringFromColumnIndex(count($this->titulos))] = 11;

        return $anchos;
    }

    /**
     * Títulos marcados; lo que se llena en amarillo y, si el producto no
     * trae esa caja, en gris. Para imprimir: acostada, a lo ancho.
     *
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $titulos = $this->filaTitulos();
        $desde = $titulos + 1;
        $hasta = $titulos + count($this->plantilla['filas']);
        $ultima = Coordinate::stringFromColumnIndex(count($this->titulos));

        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($titulos, $titulos);
        $sheet->getStyle("A{$titulos}:{$ultima}".max($titulos, $hasta))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB(self::LINEA);
        $sheet->getStyle("F{$titulos}:{$ultima}".max($titulos, $hasta))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        if ($hasta >= $desde) {
            $columnas = [count($this->titulos)];

            for ($k = 0; $k < $this->plantilla['cajas']; $k++) {
                $columnas[] = 7 + 2 * $k;
            }

            foreach ($columnas as $columna) {
                $letra = Coordinate::stringFromColumnIndex($columna);
                $sheet->getStyle("{$letra}{$desde}:{$letra}{$hasta}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::AMARILLO);
            }

            foreach ($this->plantilla['filas'] as $i => $fila) {
                for ($k = 0; $k < $this->plantilla['cajas']; $k++) {
                    // Sin caja: «Caja k» y «Cajas k» en gris.
                    if (($fila[5 + 2 * $k] ?? null) === null) {
                        $rango = Coordinate::stringFromColumnIndex(6 + 2 * $k).($desde + $i).':'.Coordinate::stringFromColumnIndex(7 + 2 * $k).($desde + $i);
                        $sheet->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::GRIS);
                    }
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
     * El código, lo del sistema y la caja quedan como texto aunque parezcan número.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        $columna = Coordinate::columnIndexFromString($cell->getColumn());
        $esTexto = $columna === 2 || $columna === 5 || ($columna >= 6 && $columna < count($this->titulos) && $columna % 2 === 0);

        if ($esTexto && is_string($value) && $cell->getRow() > $this->filaTitulos()) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * Fila de los títulos de la tabla: después del encabezado y una en blanco.
     */
    private function filaTitulos(): int
    {
        return count($this->encabezado) + 2;
    }
}
