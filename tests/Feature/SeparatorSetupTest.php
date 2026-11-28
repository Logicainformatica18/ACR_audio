<?php

namespace Tests\Feature;

use App\Services\Separator;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Rutas del separador y descarga automática de modelos (instalación portable). */
class SeparatorSetupTest extends TestCase
{
    public function test_empty_paths_default_to_the_project_separator(): void
    {
        // Son los valores por defecto de config/audio.php cuando el .env los deja vacíos.
        config([
            'audio.separator.bin' => 'tools/separador/.venv/Scripts/audio-separator.exe',
            'audio.separator.models_dir' => 'tools/separador/modelos',
        ]);
        $s = app(Separator::class);

        $this->assertSame(base_path('tools'.DIRECTORY_SEPARATOR.'separador'.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'audio-separator.exe'), $s->binary());
        $this->assertSame(base_path('tools'.DIRECTORY_SEPARATOR.'separador'.DIRECTORY_SEPARATOR.'modelos'), $s->modelsDir());
    }

    public function test_models_inside_the_project_are_downloaded_on_first_use(): void
    {
        $dir = base_path('storage/framework/testing/modelos_'.uniqid());
        config(['audio.separator.bin' => PHP_BINARY, 'audio.separator.models_dir' => $dir, 'audio.separator.auto_download' => null]);
        $s = app(Separator::class);

        $this->assertTrue($s->canDownload());
        $this->assertCount(count(config('audio.models')), $s->availableModels());
        $this->assertStringContainsString('se descarga la primera vez', $s->availableModels()['htdemucs_6s.yaml']);
        $this->assertNull($s->problemWith('htdemucs_6s.yaml'));
        $this->assertDirectoryExists($dir, 'La carpeta de modelos se crea sola');
        $this->assertNotNull($s->problemWith('modelo_inventado.yaml'));

        File::deleteDirectory($dir);
    }

    public function test_an_external_models_folder_is_never_written(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_sep_'.uniqid();
        mkdir($dir);
        touch($dir.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml');
        config(['audio.separator.bin' => PHP_BINARY, 'audio.separator.models_dir' => $dir, 'audio.separator.auto_download' => null]);
        $s = app(Separator::class);

        $this->assertFalse($s->canDownload());
        $this->assertSame(['htdemucs_6s.yaml'], array_keys($s->availableModels()));
        $this->assertStringContainsString('no está descargado', $s->problemWith('htdemucs_ft.yaml'));

        // Se puede forzar con SEPARATOR_AUTO_DOWNLOAD=true.
        config(['audio.separator.auto_download' => 'true']);
        $this->assertTrue($s->canDownload());

        File::deleteDirectory($dir);
    }

    public function test_missing_binary_points_to_the_installer(): void
    {
        config(['audio.separator.bin' => 'tools/no-existe/audio-separator.exe']);

        $this->assertStringContainsString('instalar.bat', app(Separator::class)->problemWith('htdemucs_6s.yaml'));
    }
}
