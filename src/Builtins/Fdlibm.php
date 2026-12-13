<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

/**
 * The Math functions of V8 (src/base/ieee754.cc of V8 14.6, a port of
 * fdlibm), ported line for line, so each function gives the double that
 * node 26 gives, not the double of the C library of the host (SPEC.md
 * rule 13.11). Words are the high and low 32 bits of the IEEE 754 value.
 */
final class Fdlibm
{
    // ---- Words ------------------------------------------------------------

    /** The high word as a signed 32-bit integer (int32_t). */
    private static function hi(float $x): int
    {
        $h = unpack('V2', pack('e', $x))[2];

        return $h >= 0x80000000 ? $h - 0x100000000 : $h;
    }

    /** The high word as an unsigned 32-bit integer (uint32_t). */
    private static function hiU(float $x): int
    {
        return unpack('V2', pack('e', $x))[2];
    }

    /** The low word (uint32_t). */
    private static function lo(float $x): int
    {
        return unpack('V2', pack('e', $x))[1];
    }

    private static function words(int $hi, int $lo): float
    {
        return unpack('e', pack('V2', $lo & 0xFFFFFFFF, $hi & 0xFFFFFFFF))[1];
    }

    private static function setHi(float $x, int $hi): float
    {
        return self::words($hi, self::lo($x));
    }

    private static function setLo(float $x, int $lo): float
    {
        return self::words(self::hiU($x), $lo);
    }

    // ---- Kernels ----------------------------------------------------------

    private const TWO_OVER_PI = [
        0xA2F983, 0x6E4E44, 0x1529FC, 0x2757D1, 0xF534DD, 0xC0DB62, 0x95993C,
        0x439041, 0xFE5163, 0xABDEBB, 0xC561B7, 0x246E3A, 0x424DD2, 0xE00649,
        0x2EEA09, 0xD1921C, 0xFE1DEB, 0x1CB129, 0xA73EE8, 0x8235F5, 0x2EBB44,
        0x84E99C, 0x7026B4, 0x5F7E41, 0x3991D6, 0x398353, 0x39F49C, 0x845F8B,
        0xBDF928, 0x3B1FF8, 0x97FFDE, 0x05980F, 0xEF2F11, 0x8B5A0A, 0x6D1F6D,
        0x367ECF, 0x27CB09, 0xB74F46, 0x3F669E, 0x5FEA2D, 0x7527BA, 0xC7EBE5,
        0xF17B3D, 0x0739F7, 0x8A5292, 0xEA6BFB, 0x5FB11F, 0x8D5D08, 0x560330,
        0x46FC7B, 0x6BABF0, 0xCFBC20, 0x9AF436, 0x1DA9E3, 0x91615E, 0xE61B08,
        0x659985, 0x5F14A0, 0x68408D, 0xFFD880, 0x4D7327, 0x310606, 0x1556CA,
        0x73A8C9, 0x60E27B, 0xC08C6B,
    ];

    private const NPIO2_HW = [
        0x3FF921FB, 0x400921FB, 0x4012D97C, 0x401921FB, 0x401F6A7A, 0x4022D97C,
        0x4025FDBB, 0x402921FB, 0x402C463A, 0x402F6A7A, 0x4031475C, 0x4032D97C,
        0x40346B9C, 0x4035FDBB, 0x40378FDB, 0x403921FB, 0x403AB41B, 0x403C463A,
        0x403DD85A, 0x403F6A7A, 0x40407E4C, 0x4041475C, 0x4042106C, 0x4042D97C,
        0x4043A28C, 0x40446B9C, 0x404534AC, 0x4045FDBB, 0x4046C6CB, 0x40478FDB,
        0x404858EB, 0x404921FB,
    ];

    /**
     * x reduced by multiples of pi/2: [n, y0, y1].
     *
     * @return array{int, float, float}
     */
    private static function remPio2(float $x): array
    {
        $invpio2 = 6.36619772367581382433e-01;
        $pio21 = 1.57079632673412561417e+00;
        $pio21t = 6.07710050650619224932e-11;
        $pio22 = 6.07710050630396597660e-11;
        $pio22t = 2.02226624879595063154e-21;
        $pio23 = 2.02226624871116645580e-21;
        $pio23t = 8.47842766036889956997e-32;
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix <= 0x3FE921FB) {
            return [0, $x, 0.0];
        }
        if ($ix < 0x4002D97C) {
            if ($hx > 0) {
                $z = $x - $pio21;
                if ($ix !== 0x3FF921FB) {
                    $y0 = $z - $pio21t;

                    return [1, $y0, ($z - $y0) - $pio21t];
                }
                $z -= $pio22;
                $y0 = $z - $pio22t;

                return [1, $y0, ($z - $y0) - $pio22t];
            }
            $z = $x + $pio21;
            if ($ix !== 0x3FF921FB) {
                $y0 = $z + $pio21t;

                return [-1, $y0, ($z - $y0) + $pio21t];
            }
            $z += $pio22;
            $y0 = $z + $pio22t;

            return [-1, $y0, ($z - $y0) + $pio22t];
        }
        if ($ix <= 0x413921FB) {
            $t = abs($x);
            $n = (int) ($t * $invpio2 + 0.5);
            $fn = (float) $n;
            $r = $t - $fn * $pio21;
            $w = $fn * $pio21t;
            if ($n < 32 && $ix !== self::NPIO2_HW[$n - 1]) {
                $y0 = $r - $w;
            } else {
                $j = $ix >> 20;
                $y0 = $r - $w;
                $i = $j - ((self::hiU($y0) >> 20) & 0x7FF);
                if ($i > 16) {
                    $t = $r;
                    $w = $fn * $pio22;
                    $r = $t - $w;
                    $w = $fn * $pio22t - (($t - $r) - $w);
                    $y0 = $r - $w;
                    $i = $j - ((self::hiU($y0) >> 20) & 0x7FF);
                    if ($i > 49) {
                        $t = $r;
                        $w = $fn * $pio23;
                        $r = $t - $w;
                        $w = $fn * $pio23t - (($t - $r) - $w);
                        $y0 = $r - $w;
                    }
                }
            }
            $y1 = ($r - $y0) - $w;

            return $hx < 0 ? [-$n, -$y0, -$y1] : [$n, $y0, $y1];
        }
        if ($ix >= 0x7FF00000) {
            return [0, $x - $x, $x - $x];
        }
        $e0 = ($ix >> 20) - 1046;
        $z = self::words($ix - ($e0 << 20), self::lo($x));
        $tx = [];
        for ($i = 0; $i < 2; $i++) {
            $tx[$i] = (float) (int) $z;
            $z = ($z - $tx[$i]) * 16777216.0;
        }
        $tx[2] = $z;
        $nx = 3;
        while ($tx[$nx - 1] == 0.0) {
            $nx--;
        }
        [$n, $y0, $y1] = self::kernelRemPio2($tx, $e0, $nx);

        return $hx < 0 ? [-$n, -$y0, -$y1] : [$n, $y0, $y1];
    }

    /**
     * __kernel_rem_pio2 with prec 2.
     *
     * @param  list<float>  $x
     * @return array{int, float, float}
     */
    private static function kernelRemPio2(array $x, int $e0, int $nx): array
    {
        static $pio2 = [
            1.57079625129699707031e+00, 7.54978941586159635335e-08, 5.39030252995776476554e-15,
            3.28200341580791294123e-22, 1.27065575308067607349e-29, 1.22933308981111328932e-36,
            2.73370053816464559624e-44, 2.16741683877804819444e-51,
        ];
        $two24 = 1.67772160000000000000e+07;
        $twon24 = 5.96046447753906250000e-08;
        $ipio2 = self::TWO_OVER_PI;
        $jk = 4;
        $jp = $jk;
        $jx = $nx - 1;
        $jv = intdiv($e0 - 3, 24);
        if ($jv < 0) {
            $jv = 0;
        }
        $q0 = $e0 - 24 * ($jv + 1);
        $j = $jv - $jx;
        $m = $jx + $jk;
        $f = [];
        $q = [];
        $iq = [];
        $fq = [];
        for ($i = 0; $i <= $m; $i++, $j++) {
            $f[$i] = $j < 0 ? 0.0 : (float) $ipio2[$j];
        }
        for ($i = 0; $i <= $jk; $i++) {
            for ($j = 0, $fw = 0.0; $j <= $jx; $j++) {
                $fw += $x[$j] * $f[$jx + $i - $j];
            }
            $q[$i] = $fw;
        }
        $jz = $jk;
        while (true) {
            for ($i = 0, $j = $jz, $z = $q[$jz]; $j > 0; $i++, $j--) {
                $fw = (float) (int) ($twon24 * $z);
                $iq[$i] = (int) ($z - $two24 * $fw);
                $z = $q[$j - 1] + $fw;
            }
            $z = $z * (2.0 ** $q0);
            $z -= 8.0 * floor($z * 0.125);
            $n = (int) $z;
            $z -= (float) $n;
            $ih = 0;
            if ($q0 > 0) {
                $i = $iq[$jz - 1] >> (24 - $q0);
                $n += $i;
                $iq[$jz - 1] -= $i << (24 - $q0);
                $ih = $iq[$jz - 1] >> (23 - $q0);
            } elseif ($q0 === 0) {
                $ih = $iq[$jz - 1] >> 23;
            } elseif ($z >= 0.5) {
                $ih = 2;
            }
            $carry = 0;
            if ($ih > 0) {
                $n += 1;
                for ($i = 0; $i < $jz; $i++) {
                    $j = $iq[$i];
                    if ($carry === 0) {
                        if ($j !== 0) {
                            $carry = 1;
                            $iq[$i] = 0x1000000 - $j;
                        }
                    } else {
                        $iq[$i] = 0xFFFFFF - $j;
                    }
                }
                if ($q0 === 1) {
                    $iq[$jz - 1] &= 0x7FFFFF;
                } elseif ($q0 === 2) {
                    $iq[$jz - 1] &= 0x3FFFFF;
                }
                if ($ih === 2) {
                    $z = 1.0 - $z;
                    if ($carry !== 0) {
                        $z -= 2.0 ** $q0;
                    }
                }
            }
            if ($z == 0.0) {
                $j = 0;
                for ($i = $jz - 1; $i >= $jk; $i--) {
                    $j |= $iq[$i];
                }
                if ($j === 0) {
                    for ($k = 1; $jk >= $k && $iq[$jk - $k] === 0; $k++) {
                    }
                    for ($i = $jz + 1; $i <= $jz + $k; $i++) {
                        $f[$jx + $i] = (float) $ipio2[$jv + $i];
                        for ($j = 0, $fw = 0.0; $j <= $jx; $j++) {
                            $fw += $x[$j] * $f[$jx + $i - $j];
                        }
                        $q[$i] = $fw;
                    }
                    $jz += $k;

                    continue;
                }
            }
            break;
        }
        if ($z == 0.0) {
            $jz -= 1;
            $q0 -= 24;
            while ($iq[$jz] === 0) {
                $jz--;
                $q0 -= 24;
            }
        } else {
            $z = $z * (2.0 ** -$q0);
            if ($z >= $two24) {
                $fw = (float) (int) ($twon24 * $z);
                $iq[$jz] = (int) ($z - $two24 * $fw);
                $jz += 1;
                $q0 += 24;
                $iq[$jz] = (int) $fw;
            } else {
                $iq[$jz] = (int) $z;
            }
        }
        $fw = 2.0 ** $q0;
        for ($i = $jz; $i >= 0; $i--) {
            $q[$i] = $fw * $iq[$i];
            $fw *= $twon24;
        }
        for ($i = $jz; $i >= 0; $i--) {
            for ($fw = 0.0, $k = 0; $k <= $jp && $k <= $jz - $i; $k++) {
                $fw += $pio2[$k] * $q[$i + $k];
            }
            $fq[$jz - $i] = $fw;
        }
        $fw = 0.0;
        for ($i = $jz; $i >= 0; $i--) {
            $fw += $fq[$i];
        }
        $y0 = $ih === 0 ? $fw : -$fw;
        $fw = $fq[0] - $fw;
        for ($i = 1; $i <= $jz; $i++) {
            $fw += $fq[$i];
        }
        $y1 = $ih === 0 ? $fw : -$fw;

        return [$n & 7, $y0, $y1];
    }

    private static function kernelCos(float $x, float $y): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix < 0x3E400000) {
            if ((int) $x === 0) {
                return 1.0;
            }
        }
        $z = $x * $x;
        $r = $z * (4.16666666666666019037e-02 + $z * (-1.38888888888741095749e-03 + $z * (2.48015872894767294178e-05 + $z * (-2.75573143513906633035e-07 + $z * (2.08757232129817482790e-09 + $z * -1.13596475577881948265e-11)))));
        if ($ix < 0x3FD33333) {
            return 1.0 - (0.5 * $z - ($z * $r - $x * $y));
        }
        $qx = $ix > 0x3FE90000 ? 0.28125 : self::words($ix - 0x00200000, 0);
        $iz = 0.5 * $z - $qx;
        $a = 1.0 - $qx;

        return $a - ($iz - ($z * $r - $x * $y));
    }

    private static function kernelSin(float $x, float $y, int $iy): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix < 0x3E400000) {
            if ((int) $x === 0) {
                return $x;
            }
        }
        $z = $x * $x;
        $v = $z * $x;
        $r = 8.33333333332248946124e-03 + $z * (-1.98412698298579493134e-04 + $z * (2.75573137070700676789e-06 + $z * (-2.50507602534068634195e-08 + $z * 1.58969099521155010221e-10)));
        if ($iy === 0) {
            return $x + $v * (-1.66666666666666324348e-01 + $z * $r);
        }

        return $x - (($z * (0.5 * $y - $v * $r) - $y) - $v * -1.66666666666666324348e-01);
    }

    private static function kernelTan(float $x, float $y, int $iy): float
    {
        static $t = [
            3.33333333333334091986e-01, 1.33333333333201242699e-01, 5.39682539762260521377e-02,
            2.18694882948595424599e-02, 8.86323982359930005737e-03, 3.59207910759131235356e-03,
            1.45620945432529025516e-03, 5.88041240820264096874e-04, 2.46463134818469906812e-04,
            7.81794442939557092300e-05, 7.14072491382608190305e-05, -1.85586374855275456654e-05,
            2.59073051863633712884e-05,
        ];
        $pio4 = 7.85398163397448278999e-01;
        $pio4lo = 3.06161699786838301793e-17;
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix < 0x3E300000) {
            if ((int) $x === 0) {
                if ((($ix | self::lo($x)) | ($iy + 1)) === 0) {
                    return fdiv(1.0, abs($x));
                }
                if ($iy === 1) {
                    return $x;
                }
                $w = $x + $y;
                $z = self::setLo($w, 0);
                $v = $y - ($z - $x);
                $a = -1.0 / $w;
                $tt = self::setLo($a, 0);
                $s = 1.0 + $tt * $z;

                return $tt + $a * ($s + $tt * $v);
            }
        }
        if ($ix >= 0x3FE59428) {
            if ($hx < 0) {
                $x = -$x;
                $y = -$y;
            }
            $z = $pio4 - $x;
            $w = $pio4lo - $y;
            $x = $z + $w;
            $y = 0.0;
        }
        $z = $x * $x;
        $w = $z * $z;
        $r = $t[1] + $w * ($t[3] + $w * ($t[5] + $w * ($t[7] + $w * ($t[9] + $w * $t[11]))));
        $v = $z * ($t[2] + $w * ($t[4] + $w * ($t[6] + $w * ($t[8] + $w * ($t[10] + $w * $t[12])))));
        $s = $z * $x;
        $r = $y + $z * ($s * ($r + $v) + $y);
        $r += $t[0] * $s;
        $w = $x + $r;
        if ($ix >= 0x3FE59428) {
            $v = (float) $iy;

            return (1 - (($hx >> 30) & 2)) * ($v - 2.0 * ($x - ($w * $w / ($w + $v) - $r)));
        }
        if ($iy === 1) {
            return $w;
        }
        $z = self::setLo($w, 0);
        $v = $r - ($z - $x);
        $a = -1.0 / $w;
        $tt = self::setLo($a, 0);
        $s = 1.0 + $tt * $z;

        return $tt + $a * ($s + $tt * $v);
    }

    // ---- Functions ----------------------------------------------------------

    private const PS0 = 1.66666666666666657415e-01;

    private const PS1 = -3.25565818622400915405e-01;

    private const PS2 = 2.01212532134862925881e-01;

    private const PS3 = -4.00555345006794114027e-02;

    private const PS4 = 7.91534994289814532176e-04;

    private const PS5 = 3.47933107596021167570e-05;

    private const QS1 = -2.40339491173441421878e+00;

    private const QS2 = 2.02094576023350569471e+00;

    private const QS3 = -6.88283971605453293030e-01;

    private const QS4 = 7.70381505559019352791e-02;

    private static function asinP(float $z): float
    {
        return $z * (self::PS0 + $z * (self::PS1 + $z * (self::PS2 + $z * (self::PS3 + $z * (self::PS4 + $z * self::PS5)))));
    }

    private static function asinQ(float $z): float
    {
        return 1.0 + $z * (self::QS1 + $z * (self::QS2 + $z * (self::QS3 + $z * self::QS4)));
    }

    public static function acos(float $x): float
    {
        $pi = 3.14159265358979311600e+00;
        $pio2Hi = 1.57079632679489655800e+00;
        $pio2Lo = 6.12323399573676603587e-17;
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix >= 0x3FF00000) {
            if ((($ix - 0x3FF00000) | self::lo($x)) === 0) {
                return $hx > 0 ? 0.0 : $pi + 2.0 * $pio2Lo;
            }

            return NAN;
        }
        if ($ix < 0x3FE00000) {
            if ($ix <= 0x3C600000) {
                return $pio2Hi + $pio2Lo;
            }
            $z = $x * $x;
            $r = self::asinP($z) / self::asinQ($z);

            return $pio2Hi - ($x - ($pio2Lo - $x * $r));
        }
        if ($hx < 0) {
            $z = (1.0 + $x) * 0.5;
            $p = self::asinP($z);
            $q = self::asinQ($z);
            $s = sqrt($z);
            $r = $p / $q;
            $w = $r * $s - $pio2Lo;

            return $pi - 2.0 * ($s + $w);
        }
        $z = (1.0 - $x) * 0.5;
        $s = sqrt($z);
        $df = self::setLo($s, 0);
        $c = ($z - $df * $df) / ($s + $df);
        $r = self::asinP($z) / self::asinQ($z);
        $w = $r * $s + $c;

        return 2.0 * ($df + $w);
    }

    public static function acosh(float $x): float
    {
        $hx = self::hi($x);
        $lx = self::lo($x);
        if ($hx < 0x3FF00000) {
            return NAN;
        }
        if ($hx >= 0x41B00000) {
            return $hx >= 0x7FF00000 ? $x + $x : self::log($x) + 6.93147180559945286227e-01;
        }
        if ((($hx - 0x3FF00000) | $lx) === 0) {
            return 0.0;
        }
        if ($hx > 0x40000000) {
            $t = $x * $x;

            return self::log(2.0 * $x - 1.0 / ($x + sqrt($t - 1.0)));
        }
        $t = $x - 1.0;

        return self::log1p($t + sqrt(2.0 * $t + $t * $t));
    }

    public static function asin(float $x): float
    {
        $pio2Hi = 1.57079632679489655800e+00;
        $pio2Lo = 6.12323399573676603587e-17;
        $pio4Hi = 7.85398163397448278999e-01;
        $t = 0.0;
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix >= 0x3FF00000) {
            if ((($ix - 0x3FF00000) | self::lo($x)) === 0) {
                return $x * $pio2Hi + $x * $pio2Lo;
            }

            return NAN;
        }
        if ($ix < 0x3FE00000) {
            if ($ix < 0x3E400000) {
                if (1.0e300 + $x > 1.0) {
                    return $x;
                }
            } else {
                $t = $x * $x;
            }
            $w = self::asinP($t) / self::asinQ($t);

            return $x + $x * $w;
        }
        $w = 1.0 - abs($x);
        $t = $w * 0.5;
        $p = self::asinP($t);
        $q = self::asinQ($t);
        $s = sqrt($t);
        if ($ix >= 0x3FEF3333) {
            $w = $p / $q;
            $t = $pio2Hi - (2.0 * ($s + $s * $w) - $pio2Lo);
        } else {
            $w = self::setLo($s, 0);
            $c = ($t - $w * $w) / ($s + $w);
            $r = $p / $q;
            $p = 2.0 * $s * $r - ($pio2Lo - 2.0 * $c);
            $q = $pio4Hi - 2.0 * $w;
            $t = $pio4Hi - ($p - $q);
        }

        return $hx > 0 ? $t : -$t;
    }

    public static function asinh(float $x): float
    {
        $ln2 = 6.93147180559945286227e-01;
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix >= 0x7FF00000) {
            return $x + $x;
        }
        if ($ix < 0x3E300000) {
            if (1.0e300 + $x > 1.0) {
                return $x;
            }
        }
        if ($ix > 0x41B00000) {
            $w = self::log(abs($x)) + $ln2;
        } elseif ($ix > 0x40000000) {
            $t = abs($x);
            $w = self::log(2.0 * $t + 1.0 / (sqrt($x * $x + 1.0) + $t));
        } else {
            $t = $x * $x;
            $w = self::log1p(abs($x) + $t / (1.0 + sqrt(1.0 + $t)));
        }

        return $hx > 0 ? $w : -$w;
    }

    public static function atan(float $x): float
    {
        static $atanhi = [4.63647609000806093515e-01, 7.85398163397448278999e-01, 9.82793723247329054082e-01, 1.57079632679489655800e+00];
        static $atanlo = [2.26987774529616870924e-17, 3.06161699786838301793e-17, 1.39033110312309984516e-17, 6.12323399573676603587e-17];
        static $at = [
            3.33333333333329318027e-01, -1.99999999998764832476e-01, 1.42857142725034663711e-01,
            -1.11111104054623557880e-01, 9.09088713343650656196e-02, -7.69187620504482999495e-02,
            6.66107313738753120669e-02, -5.83357013379057348645e-02, 4.97687799461593236017e-02,
            -3.65315727442169155270e-02, 1.62858201153657823623e-02,
        ];
        $hx = self::hi($x);
        $ix = $hx & 0x7FFFFFFF;
        if ($ix >= 0x44100000) {
            $low = self::lo($x);
            if ($ix > 0x7FF00000 || ($ix === 0x7FF00000 && $low !== 0)) {
                return $x + $x;
            }

            return $hx > 0 ? $atanhi[3] + $atanlo[3] : -$atanhi[3] - $atanlo[3];
        }
        if ($ix < 0x3FDC0000) {
            if ($ix < 0x3E400000) {
                if (1.0e300 + $x > 1.0) {
                    return $x;
                }
            }
            $id = -1;
        } else {
            $x = abs($x);
            if ($ix < 0x3FF30000) {
                if ($ix < 0x3FE60000) {
                    $id = 0;
                    $x = (2.0 * $x - 1.0) / (2.0 + $x);
                } else {
                    $id = 1;
                    $x = ($x - 1.0) / ($x + 1.0);
                }
            } elseif ($ix < 0x40038000) {
                $id = 2;
                $x = ($x - 1.5) / (1.0 + 1.5 * $x);
            } else {
                $id = 3;
                $x = -1.0 / $x;
            }
        }
        $z = $x * $x;
        $w = $z * $z;
        $s1 = $z * ($at[0] + $w * ($at[2] + $w * ($at[4] + $w * ($at[6] + $w * ($at[8] + $w * $at[10])))));
        $s2 = $w * ($at[1] + $w * ($at[3] + $w * ($at[5] + $w * ($at[7] + $w * $at[9]))));
        if ($id < 0) {
            return $x - $x * ($s1 + $s2);
        }
        $z = $atanhi[$id] - (($x * ($s1 + $s2) - $atanlo[$id]) - $x);

        return $hx < 0 ? -$z : $z;
    }

    public static function atan2(float $y, float $x): float
    {
        $tiny = 1.0e-300;
        $piO4 = 7.8539816339744827900E-01;
        $piO2 = 1.5707963267948965580E+00;
        $pi = 3.1415926535897931160E+00;
        $piLo = 1.2246467991473531772E-16;
        $hx = self::hi($x);
        $lx = self::lo($x);
        $ix = $hx & 0x7FFFFFFF;
        $hy = self::hi($y);
        $ly = self::lo($y);
        $iy = $hy & 0x7FFFFFFF;
        if (($ix | ($lx !== 0 ? 1 : 0)) > 0x7FF00000 || ($iy | ($ly !== 0 ? 1 : 0)) > 0x7FF00000) {
            return $x + $y;
        }
        if ($hx === 0x3FF00000 && $lx === 0) {
            return self::atan($y);
        }
        $m = (($hy >> 31) & 1) | (($hx >> 30) & 2);
        if (($iy | $ly) === 0) {
            return match ($m) {
                0, 1 => $y,
                2 => $pi + $tiny,
                default => -$pi - $tiny,
            };
        }
        if (($ix | $lx) === 0) {
            return $hy < 0 ? -$piO2 - $tiny : $piO2 + $tiny;
        }
        if ($ix === 0x7FF00000) {
            if ($iy === 0x7FF00000) {
                return match ($m) {
                    0 => $piO4 + $tiny,
                    1 => -$piO4 - $tiny,
                    2 => 3.0 * $piO4 + $tiny,
                    default => -3.0 * $piO4 - $tiny,
                };
            }

            return match ($m) {
                0 => 0.0,
                1 => -0.0,
                2 => $pi + $tiny,
                default => -$pi - $tiny,
            };
        }
        if ($iy === 0x7FF00000) {
            return $hy < 0 ? -$piO2 - $tiny : $piO2 + $tiny;
        }
        $k = ($iy - $ix) >> 20;
        if ($k > 60) {
            $z = $piO2 + 0.5 * $piLo;
            $m &= 1;
        } elseif ($hx < 0 && $k < -60) {
            $z = 0.0;
        } else {
            $z = self::atan(abs($y / $x));
        }

        return match ($m) {
            0 => $z,
            1 => -$z,
            2 => $pi - ($z - $piLo),
            default => ($z - $piLo) - $pi,
        };
    }

    public static function cos(float $x): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix <= 0x3FE921FB) {
            return self::kernelCos($x, 0.0);
        }
        if ($ix >= 0x7FF00000) {
            return NAN;
        }
        [$n, $y0, $y1] = self::remPio2($x);

        return match ($n & 3) {
            0 => self::kernelCos($y0, $y1),
            1 => -self::kernelSin($y0, $y1, 1),
            2 => -self::kernelCos($y0, $y1),
            default => self::kernelSin($y0, $y1, 1),
        };
    }

    public static function sin(float $x): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix <= 0x3FE921FB) {
            return self::kernelSin($x, 0.0, 0);
        }
        if ($ix >= 0x7FF00000) {
            return NAN;
        }
        [$n, $y0, $y1] = self::remPio2($x);

        return match ($n & 3) {
            0 => self::kernelSin($y0, $y1, 1),
            1 => self::kernelCos($y0, $y1),
            2 => -self::kernelSin($y0, $y1, 1),
            default => -self::kernelCos($y0, $y1),
        };
    }

    public static function tan(float $x): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix <= 0x3FE921FB) {
            return self::kernelTan($x, 0.0, 1);
        }
        if ($ix >= 0x7FF00000) {
            return NAN;
        }
        [$n, $y0, $y1] = self::remPio2($x);

        return self::kernelTan($y0, $y1, 1 - (($n & 1) << 1));
    }

    public static function exp(float $x): float
    {
        $halF = [0.5, -0.5];
        $ln2HI = [6.93147180369123816490e-01, -6.93147180369123816490e-01];
        $ln2LO = [1.90821492927058770002e-10, -1.90821492927058770002e-10];
        $twom1000 = 9.33263618503218878990e-302;
        $hi = 0.0;
        $lo = 0.0;
        $k = 0;
        $hx = self::hiU($x);
        $xsb = ($hx >> 31) & 1;
        $hx &= 0x7FFFFFFF;
        if ($hx >= 0x40862E42) {
            if ($hx >= 0x7FF00000) {
                if ((($hx & 0xFFFFF) | self::lo($x)) !== 0) {
                    return $x + $x;
                }

                return $xsb === 0 ? $x : 0.0;
            }
            if ($x > 7.09782712893383973096e+02) {
                return INF;
            }
            if ($x < -7.45133219101941108420e+02) {
                return 0.0;
            }
        }
        if ($hx > 0x3FD62E42) {
            if ($hx < 0x3FF0A2B2) {
                if ($x == 1.0) {
                    return 2.718281828459045;
                }
                $hi = $x - $ln2HI[$xsb];
                $lo = $ln2LO[$xsb];
                $k = 1 - $xsb - $xsb;
            } else {
                $k = (int) (1.44269504088896338700e+00 * $x + $halF[$xsb]);
                $t = (float) $k;
                $hi = $x - $t * $ln2HI[0];
                $lo = $t * $ln2LO[0];
            }
            $x = $hi - $lo;
        } elseif ($hx < 0x3E300000) {
            if (1.0e300 + $x > 1.0) {
                return 1.0 + $x;
            }
        } else {
            $k = 0;
        }
        $t = $x * $x;
        $twopk = $k >= -1021 ? self::words(0x3FF00000 + ($k << 20), 0) : self::words(0x3FF00000 + (($k + 1000) << 20), 0);
        $c = $x - $t * (1.66666666666666019037e-01 + $t * (-2.77777777770155933842e-03 + $t * (6.61375632143793436117e-05 + $t * (-1.65339022054652515390e-06 + $t * 4.13813679705723846039e-08))));
        if ($k === 0) {
            return 1.0 - (($x * $c) / ($c - 2.0) - $x);
        }
        $y = 1.0 - (($lo - ($x * $c) / (2.0 - $c)) - $hi);
        if ($k >= -1021) {
            if ($k === 1024) {
                return $y * 2.0 * 8.988465674311579539e307;
            }

            return $y * $twopk;
        }

        return $y * $twopk * $twom1000;
    }

    public static function atanh(float $x): float
    {
        $hx = self::hi($x);
        $lx = self::lo($x);
        $ix = $hx & 0x7FFFFFFF;
        if (($ix | ($lx !== 0 ? 1 : 0)) > 0x3FF00000) {
            return NAN;
        }
        if ($ix === 0x3FF00000) {
            return $x > 0 ? INF : -INF;
        }
        if ($ix < 0x3E300000 && (1e300 + $x) > 0.0) {
            return $x;
        }
        $x = self::setHi($x, $ix);
        if ($ix < 0x3FE00000) {
            $t = $x + $x;
            $t = 0.5 * self::log1p($t + $t * $x / (1.0 - $x));
        } else {
            $t = 0.5 * self::log1p(($x + $x) / (1.0 - $x));
        }

        return $hx >= 0 ? $t : -$t;
    }

    private const LG1 = 6.666666666666735130e-01;

    private const LG2 = 3.999999999940941908e-01;

    private const LG3 = 2.857142874366239149e-01;

    private const LG4 = 2.222219843214978396e-01;

    private const LG5 = 1.818357216161805012e-01;

    private const LG6 = 1.531383769920937332e-01;

    private const LG7 = 1.479819860511658591e-01;

    public static function log(float $x): float
    {
        $ln2Hi = 6.93147180369123816490e-01;
        $ln2Lo = 1.90821492927058770002e-10;
        $hx = self::hi($x);
        $lx = self::lo($x);
        $k = 0;
        if ($hx < 0x00100000) {
            if ((($hx & 0x7FFFFFFF) | $lx) === 0) {
                return -INF;
            }
            if ($hx < 0) {
                return NAN;
            }
            $k -= 54;
            $x *= 1.80143985094819840000e+16;
            $hx = self::hi($x);
        }
        if ($hx >= 0x7FF00000) {
            return $x + $x;
        }
        $k += ($hx >> 20) - 1023;
        $hx &= 0x000FFFFF;
        $i = ($hx + 0x95F64) & 0x100000;
        $x = self::setHi($x, $hx | ($i ^ 0x3FF00000));
        $k += $i >> 20;
        $f = $x - 1.0;
        if ((0x000FFFFF & (2 + $hx)) < 3) {
            if ($f == 0.0) {
                if ($k === 0) {
                    return 0.0;
                }
                $dk = (float) $k;

                return $dk * $ln2Hi + $dk * $ln2Lo;
            }
            $r = $f * $f * (0.5 - 0.33333333333333333 * $f);
            if ($k === 0) {
                return $f - $r;
            }
            $dk = (float) $k;

            return $dk * $ln2Hi - (($r - $dk * $ln2Lo) - $f);
        }
        $s = $f / (2.0 + $f);
        $dk = (float) $k;
        $z = $s * $s;
        $i = $hx - 0x6147A;
        $w = $z * $z;
        $j = 0x6B851 - $hx;
        $t1 = $w * (self::LG2 + $w * (self::LG4 + $w * self::LG6));
        $t2 = $z * (self::LG1 + $w * (self::LG3 + $w * (self::LG5 + $w * self::LG7)));
        $i |= $j;
        $r = $t2 + $t1;
        if ($i > 0) {
            $hfsq = 0.5 * $f * $f;
            if ($k === 0) {
                return $f - ($hfsq - $s * ($hfsq + $r));
            }

            return $dk * $ln2Hi - (($hfsq - ($s * ($hfsq + $r) + $dk * $ln2Lo)) - $f);
        }
        if ($k === 0) {
            return $f - $s * ($f - $r);
        }

        return $dk * $ln2Hi - (($s * ($f - $r) - $dk * $ln2Lo) - $f);
    }

    public static function log1p(float $x): float
    {
        $ln2Hi = 6.93147180369123816490e-01;
        $ln2Lo = 1.90821492927058770002e-10;
        $hx = self::hi($x);
        $ax = $hx & 0x7FFFFFFF;
        $k = 1;
        $f = 0.0;
        $hu = 0;
        $c = 0.0;
        if ($hx < 0x3FDA827A) {
            if ($ax >= 0x3FF00000) {
                return $x == -1.0 ? -INF : NAN;
            }
            if ($ax < 0x3E200000) {
                if (1.80143985094819840000e+16 + $x > 0.0 && $ax < 0x3C900000) {
                    return $x;
                }

                return $x - $x * $x * 0.5;
            }
            if ($hx > 0 || $hx <= -1076707644) { // (int32_t) 0xBFD2BEC4
                $k = 0;
                $f = $x;
                $hu = 1;
            }
        }
        if ($hx >= 0x7FF00000) {
            return $x + $x;
        }
        if ($k !== 0) {
            if ($hx < 0x43400000) {
                $u = 1.0 + $x;
                $hu = self::hi($u);
                $k = ($hu >> 20) - 1023;
                $c = $k > 0 ? 1.0 - ($u - $x) : $x - ($u - 1.0);
                $c /= $u;
            } else {
                $u = $x;
                $hu = self::hi($u);
                $k = ($hu >> 20) - 1023;
                $c = 0.0;
            }
            $hu &= 0x000FFFFF;
            if ($hu < 0x6A09E) {
                $u = self::setHi($u, $hu | 0x3FF00000);
            } else {
                $k += 1;
                $u = self::setHi($u, $hu | 0x3FE00000);
                $hu = (0x00100000 - $hu) >> 2;
            }
            $f = $u - 1.0;
        }
        $hfsq = 0.5 * $f * $f;
        if ($hu === 0) {
            if ($f == 0.0) {
                if ($k === 0) {
                    return 0.0;
                }
                $c += $k * $ln2Lo;

                return $k * $ln2Hi + $c;
            }
            $r = $hfsq * (1.0 - 0.66666666666666666 * $f);
            if ($k === 0) {
                return $f - $r;
            }

            return $k * $ln2Hi - (($r - ($k * $ln2Lo + $c)) - $f);
        }
        $s = $f / (2.0 + $f);
        $z = $s * $s;
        $r = $z * (self::LG1 + $z * (self::LG2 + $z * (self::LG3 + $z * (self::LG4 + $z * (self::LG5 + $z * (self::LG6 + $z * self::LG7))))));
        if ($k === 0) {
            return $f - ($hfsq - $s * ($hfsq + $r));
        }

        return $k * $ln2Hi - (($hfsq - ($s * ($hfsq + $r) + ($k * $ln2Lo + $c))) - $f);
    }

    private static function kLog1p(float $f): float
    {
        $s = $f / (2.0 + $f);
        $z = $s * $s;
        $w = $z * $z;
        $t1 = $w * (self::LG2 + $w * (self::LG4 + $w * self::LG6));
        $t2 = $z * (self::LG1 + $w * (self::LG3 + $w * (self::LG5 + $w * self::LG7)));
        $r = $t2 + $t1;
        $hfsq = 0.5 * $f * $f;

        return $s * ($hfsq + $r);
    }

    public static function log2(float $x): float
    {
        $ivln2hi = 1.44269504072144627571e+00;
        $ivln2lo = 1.67517131648865118353e-10;
        $hx = self::hi($x);
        $lx = self::lo($x);
        $k = 0;
        if ($hx < 0x00100000) {
            if ((($hx & 0x7FFFFFFF) | $lx) === 0) {
                return -INF;
            }
            if ($hx < 0) {
                return NAN;
            }
            $k -= 54;
            $x *= 1.80143985094819840000e+16;
            $hx = self::hi($x);
        }
        if ($hx >= 0x7FF00000) {
            return $x + $x;
        }
        if ($hx === 0x3FF00000 && $lx === 0) {
            return 0.0;
        }
        $k += ($hx >> 20) - 1023;
        $hx &= 0x000FFFFF;
        $i = ($hx + 0x95F64) & 0x100000;
        $x = self::setHi($x, $hx | ($i ^ 0x3FF00000));
        $k += $i >> 20;
        $y = (float) $k;
        $f = $x - 1.0;
        $hfsq = 0.5 * $f * $f;
        $r = self::kLog1p($f);
        $hi = self::setLo($f - $hfsq, 0);
        $lo = ($f - $hi) - $hfsq + $r;
        $valHi = $hi * $ivln2hi;
        $valLo = ($lo + $hi) * $ivln2lo + $lo * $ivln2hi;
        $w = $y + $valHi;
        $valLo += ($y - $w) + $valHi;
        $valHi = $w;

        return $valLo + $valHi;
    }

    public static function log10(float $x): float
    {
        $hx = self::hi($x);
        $lx = self::lo($x);
        $k = 0;
        if ($hx < 0x00100000) {
            if ((($hx & 0x7FFFFFFF) | $lx) === 0) {
                return -INF;
            }
            if ($hx < 0) {
                return NAN;
            }
            $k -= 54;
            $x *= 1.80143985094819840000e+16;
            $hx = self::hi($x);
            $lx = self::lo($x);
        }
        if ($hx >= 0x7FF00000) {
            return $x + $x;
        }
        if ($hx === 0x3FF00000 && $lx === 0) {
            return 0.0;
        }
        $k += ($hx >> 20) - 1023;
        $i = ($k & 0x80000000) >> 31;
        $hx = ($hx & 0x000FFFFF) | ((0x3FF - $i) << 20);
        $y = (float) ($k + $i);
        $x = self::words($hx, $lx);
        $z = $y * 3.69423907715893078616e-13 + 4.34294481903251816668e-01 * self::log($x);

        return $z + $y * 3.01029995663611771306e-01;
    }

    public static function expm1(float $x): float
    {
        $ln2Hi = 6.93147180369123816490e-01;
        $ln2Lo = 1.90821492927058770002e-10;
        $huge = 1.0e+300;
        $c = 0.0;
        $hx = self::hiU($x);
        $xsb = $hx & 0x80000000;
        $hx &= 0x7FFFFFFF;
        if ($hx >= 0x4043687A) {
            if ($hx >= 0x40862E42) {
                if ($hx >= 0x7FF00000) {
                    if ((($hx & 0xFFFFF) | self::lo($x)) !== 0) {
                        return $x + $x;
                    }

                    return $xsb === 0 ? $x : -1.0;
                }
                if ($x > 7.09782712893383973096e+02) {
                    return INF;
                }
            }
            if ($xsb !== 0) {
                if ($x + 1.0e-300 < 0.0) {
                    return 1.0e-300 - 1.0;
                }
            }
        }
        if ($hx > 0x3FD62E42) {
            if ($hx < 0x3FF0A2B2) {
                if ($xsb === 0) {
                    $hi = $x - $ln2Hi;
                    $lo = $ln2Lo;
                    $k = 1;
                } else {
                    $hi = $x + $ln2Hi;
                    $lo = -$ln2Lo;
                    $k = -1;
                }
            } else {
                $k = (int) (1.44269504088896338700e+00 * $x + ($xsb === 0 ? 0.5 : -0.5));
                $t = (float) $k;
                $hi = $x - $t * $ln2Hi;
                $lo = $t * $ln2Lo;
            }
            $x = $hi - $lo;
            $c = ($hi - $x) - $lo;
        } elseif ($hx < 0x3C900000) {
            $t = $huge + $x;

            return $x - ($t - ($huge + $x));
        } else {
            $k = 0;
        }
        $hfx = 0.5 * $x;
        $hxs = $x * $hfx;
        $r1 = 1.0 + $hxs * (-3.33333333333331316428e-02 + $hxs * (1.58730158725481460165e-03 + $hxs * (-7.93650757867487942473e-05 + $hxs * (4.00821782732936239552e-06 + $hxs * -2.01099218183624371326e-07))));
        $t = 3.0 - $r1 * $hfx;
        $e = $hxs * (($r1 - $t) / (6.0 - $x * $t));
        if ($k === 0) {
            return $x - ($x * $e - $hxs);
        }
        $twopk = self::words(0x3FF00000 + ($k << 20), 0);
        $e = ($x * ($e - $c) - $c);
        $e -= $hxs;
        if ($k === -1) {
            return 0.5 * ($x - $e) - 0.5;
        }
        if ($k === 1) {
            if ($x < -0.25) {
                return -2.0 * ($e - ($x + 0.5));
            }

            return 1.0 + 2.0 * ($x - $e);
        }
        if ($k <= -2 || $k > 56) {
            $y = 1.0 - ($e - $x);
            if ($k === 1024) {
                $y = $y * 2.0 * 8.98846567431158e+307;
            } else {
                $y = $y * $twopk;
            }

            return $y - 1.0;
        }
        if ($k < 20) {
            $t = self::words(0x3FF00000 - (0x200000 >> $k), 0);
            $y = $t - ($e - $x);

            return $y * $twopk;
        }
        $t = self::words((0x3FF - $k) << 20, 0);
        $y = $x - ($e + $t);
        $y += 1.0;

        return $y * $twopk;
    }

    public static function cbrt(float $x): float
    {
        $hx = self::hiU($x);
        $low = self::lo($x);
        $sign = $hx & 0x80000000;
        $hx ^= $sign;
        if ($hx >= 0x7FF00000) {
            return $x + $x;
        }
        if ($hx < 0x00100000) {
            if (($hx | $low) === 0) {
                return $x;
            }
            $t = self::words(0x43500000, 0);
            $t *= $x;
            $high = self::hiU($t);
            $t = self::words($sign | (intdiv($high & 0x7FFFFFFF, 3) + 696219795), 0);
        } else {
            $t = self::words($sign | (intdiv($hx, 3) + 715094163), 0);
        }
        $r = ($t * $t) * ($t / $x);
        $t = $t * ((1.87595182427177009643 + $r * (-1.88497979543377169875 + $r * 1.621429720105354466140)) + (($r * $r) * $r) * (-0.758397934778766047437 + $r * 0.145996192886612446982));
        $hiWord = self::hiU($t);
        $loWord = self::lo($t) + 0x80000000;
        if ($loWord > 0xFFFFFFFF) {
            $loWord -= 0x100000000;
            $hiWord += 1;
        }
        $t = self::words($hiWord, $loWord & 0xC0000000);
        $s = $t * $t;
        $r = $x / $s;
        $w = $t + $t;
        $r = ($r - $t) / ($w + $r);

        return $t + $t * $r;
    }

    public static function cosh(float $x): float
    {
        $ix = self::hi($x) & 0x7FFFFFFF;
        if ($ix < 0x3FD62E43) {
            $t = self::expm1(abs($x));
            $w = 1.0 + $t;
            if ($ix < 0x3C800000) {
                return $w;
            }

            return 1.0 + ($t * $t) / ($w + $w);
        }
        if ($ix < 0x40360000) {
            $t = self::exp(abs($x));

            return 0.5 * $t + 0.5 / $t;
        }
        if ($ix < 0x40862E42) {
            return 0.5 * self::exp(abs($x));
        }
        if (abs($x) <= 710.4758600739439) {
            $w = self::exp(0.5 * abs($x));
            $t = 0.5 * $w;

            return $t * $w;
        }
        if ($ix >= 0x7FF00000) {
            return $x * $x;
        }

        return INF;
    }

    public static function sinh(float $x): float
    {
        $h = $x < 0 ? -0.5 : 0.5;
        $ax = abs($x);
        if ($ax < 22) {
            if ($ax < 3.725290298461914e-9) {
                return $x;
            }
            $t = self::expm1($ax);
            if ($ax < 1) {
                return $h * (2 * $t - $t * $t / ($t + 1));
            }

            return $h * ($t + $t / ($t + 1));
        }
        if ($ax < 709.7822265625) {
            return $h * self::exp($ax);
        }
        if ($ax <= 710.4758600739439) {
            $w = self::exp(0.5 * $ax);
            $t = $h * $w;

            return $t * $w;
        }

        return $x * 1.0e307;
    }

    public static function tanh(float $x): float
    {
        $jx = self::hi($x);
        $ix = $jx & 0x7FFFFFFF;
        if ($ix >= 0x7FF00000) {
            return $jx >= 0 ? 1.0 / $x + 1.0 : 1.0 / $x - 1.0;
        }
        if ($ix < 0x40360000) {
            if ($ix < 0x3E300000) {
                if (1.0e300 + $x > 1.0) {
                    return $x;
                }
            }
            if ($ix >= 0x3FF00000) {
                $t = self::expm1(2.0 * abs($x));
                $z = 1.0 - 2.0 / ($t + 2.0);
            } else {
                $t = self::expm1(-2.0 * abs($x));
                $z = -$t / ($t + 2.0);
            }
        } else {
            $z = 1.0 - 1.0e-300;
        }

        return $jx >= 0 ? $z : -$z;
    }

    /** V8 Math.hypot (builtins/math.tq): the fast path for up to 3 values, else Kahan summation. */
    public static function hypot(array $values): float
    {
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }
        $abs = array_map(static fn (float $v): float => abs($v), $values);
        if ($count === 1) {
            return $abs[0];
        }
        if ($count <= 3) {
            foreach ($abs as $v) {
                if ($v === INF) {
                    return INF;
                }
            }
            $max = max($abs);
            foreach ($abs as $v) {
                if (is_nan($v)) {
                    return NAN;
                }
            }
            if ($max == 0.0) {
                return 0.0;
            }
            [$a, $b] = $abs;
            if ($count === 2) {
                return sqrt(($a / $max) * ($a / $max) + ($b / $max) * ($b / $max)) * $max;
            }
            $c = $abs[2];
            $powerA = ($a / $max) * ($a / $max);
            $powerB = ($b / $max) * ($b / $max);
            $compensation = ($powerA + $powerB) - $powerA - $powerB;
            $powerC = ($c / $max) * ($c / $max) - $compensation;

            return sqrt($powerA + $powerB + $powerC) * $max;
        }
        $max = 0.0;
        $nan = false;
        foreach ($abs as $v) {
            if (is_nan($v)) {
                $nan = true;
            } elseif ($v > $max) {
                $max = $v;
            }
        }
        if ($max === INF) {
            return INF;
        }
        if ($nan) {
            return NAN;
        }
        if ($max == 0.0) {
            return 0.0;
        }
        $sum = 0.0;
        $compensation = 0.0;
        foreach ($abs as $v) {
            $n = $v / $max;
            $summand = $n * $n - $compensation;
            $preliminary = $sum + $summand;
            $compensation = ($preliminary - $sum) - $summand;
            $sum = $preliminary;
        }

        return sqrt($sum) * $max;
    }
}
