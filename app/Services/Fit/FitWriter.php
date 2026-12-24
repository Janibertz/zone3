<?php

namespace App\Services\Fit;

/**
 * Schreibt eine FIT-Datei: Kopf, Nachrichten, Prüfsumme. Das Gegenstück zu
 * {@see FitDecoder}, so klein wie möglich — es kennt keine Nachrichten, nur
 * Felder mit Nummer, Typ und Wert. Was in eine Datei gehört, entscheidet der
 * Aufrufer ({@see RideFitFile}).
 *
 * Alles Little Endian. Ein fehlender Wert (null) wird als FITs „ungültig“
 * geschrieben, nie als 0: eine Null beim Puls wäre ein Messwert.
 */
class FitWriter
{
    /** Sekunden zwischen 01.01.1970 und FITs Nullpunkt (31.12.1989). */
    public const EPOCH = 631065600;

    public const ENUM    = 'enum';
    public const UINT8   = 'uint8';
    public const UINT16  = 'uint16';
    public const UINT32  = 'uint32';
    public const UINT32Z = 'uint32z';

    /** Typ → [Kennung im Dateiformat, Bytes, pack()-Zeichen, „ungültig“]. */
    private const TYPES = [
        self::ENUM    => [0x00, 1, 'C', 0xFF],
        self::UINT8   => [0x02, 1, 'C', 0xFF],
        self::UINT16  => [0x84, 2, 'v', 0xFFFF],
        self::UINT32  => [0x86, 4, 'V', 0xFFFFFFFF],
        self::UINT32Z => [0x8C, 4, 'V', 0],
    ];

    private const CRC_TABLE = [
        0x0000, 0xCC01, 0xD801, 0x1400, 0xF001, 0x3C00, 0x2800, 0xE401,
        0xA001, 0x6C00, 0x7800, 0xB401, 0x5000, 0x9C01, 0x8801, 0x4400,
    ];

    private string $body = '';

    /** Welche Felder die zuletzt beschriebene Nachricht je lokalem Typ hat. */
    private array $defined = [];

    /**
     * Eine Nachricht anhängen.
     *
     * @param  int  $local   lokaler Typ (0–15), je Nachrichtenart ein eigener
     * @param  int  $global  Nummer der Nachricht im FIT-Profil
     * @param  list<array{0:int,1:string,2:int|float|null}>  $fields  [Feldnummer, Typ, Wert]
     */
    public function message(int $local, int $global, array $fields): void
    {
        $signature = $global.':'.implode(',', array_map(fn ($f) => $f[0].$f[1], $fields));

        if (($this->defined[$local] ?? null) !== $signature) {
            $this->body .= pack('CCCvC', 0x40 | $local, 0, 0, $global, count($fields));
            foreach ($fields as [$number, $type]) {
                [$base, $size] = self::TYPES[$type];
                $this->body .= pack('CCC', $number, $size, $base);
            }
            $this->defined[$local] = $signature;
        }

        $this->body .= pack('C', $local);
        foreach ($fields as [, $type, $value]) {
            [, , $format, $invalid] = self::TYPES[$type];
            $max = $type === self::UINT32Z ? 0xFFFFFFFF : $invalid - 1;
            $this->body .= pack($format, $value === null ? $invalid : max(0, min($max, (int) round($value))));
        }
    }

    /** Die fertige Datei. */
    public function bytes(): string
    {
        // Protokoll 2.0, Profil 21.x — gelesen wird nach den Feldnummern, nicht danach.
        $header = pack('CCvV', 14, 0x20, 2100, strlen($this->body)).'.FIT';
        $header .= pack('v', self::crc($header));

        return $header.$this->body.pack('v', self::crc($header.$this->body));
    }

    /** Unix-Sekunden in FIT-Sekunden. */
    public static function time(int $unix): int
    {
        return $unix - self::EPOCH;
    }

    public static function crc(string $bytes): int
    {
        $crc = 0;

        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $byte = ord($bytes[$i]);

            $tmp = self::CRC_TABLE[$crc & 0xF];
            $crc = ($crc >> 4) & 0x0FFF;
            $crc = $crc ^ $tmp ^ self::CRC_TABLE[$byte & 0xF];

            $tmp = self::CRC_TABLE[$crc & 0xF];
            $crc = ($crc >> 4) & 0x0FFF;
            $crc = $crc ^ $tmp ^ self::CRC_TABLE[($byte >> 4) & 0xF];
        }

        return $crc;
    }
}
