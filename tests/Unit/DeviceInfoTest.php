<?php

namespace Tests\Unit;

use App\Services\DeviceInfo;
use PHPUnit\Framework\TestCase;

/** Línea «Dispositivo: … · torch …» que encabeza el log de cada trabajo. */
class DeviceInfoTest extends TestCase
{
    public function test_reads_the_device_and_torch_from_real_audio_separator_output(): void
    {
        // Líneas reales de la separación de la canción 46 (lanzada desde la cola).
        $output = <<<'LOG'
            2026-12-07 22:48:23.191 - INFO - separator - Python Version: 3.12.10
            2026-12-07 22:48:23.191 - INFO - separator - PyTorch Version: 2.11.0+cu128
            2026-12-07 22:48:23.231 - INFO - separator - CUDA is available in Torch, setting Torch device to CUDA
            LOG;

        $this->assertSame('Dispositivo: cuda · torch 2.11.0+cu128', DeviceInfo::fromSeparatorOutput($output));
    }

    public function test_cpu_and_unknown(): void
    {
        $this->assertSame('Dispositivo: cpu · torch 2.5.1',
            DeviceInfo::fromSeparatorOutput("PyTorch Version: 2.5.1\nNo hardware acceleration could be configured, running in CPU mode\nsetting Torch device to CPU"));
        $this->assertSame('Dispositivo: desconocido · torch desconocida', DeviceInfo::fromSeparatorOutput('Error: no se pudo leer el archivo'));
        $this->assertSame('Dispositivo: cpu · torch 2.11.0', DeviceInfo::line('cpu', '2.11.0', 'no se muestra en CPU'));
    }

    public function test_reads_the_line_written_by_guitarras_py(): void
    {
        $this->assertSame('Dispositivo: cuda (NVIDIA GeForce RTX 5060 Ti) con fp16 · torch 2.11.0+cu128',
            DeviceInfo::fromGuitarOutput("Paso 1\nDispositivo: cuda (NVIDIA GeForce RTX 5060 Ti) con fp16 · torch 2.11.0+cu128\nProgreso: 10%|"));
        $this->assertNull(DeviceInfo::fromGuitarOutput('Error: falta el modelo'));
    }
}
