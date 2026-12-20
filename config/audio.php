<?php

/*
|--------------------------------------------------------------------------
| ACR Audio
|--------------------------------------------------------------------------
| Configuración del almacenamiento de audios y del motor de separación.
| Los valores se leen del .env (ver .env.example).
*/

return [

    // La carpeta base de los audios es el disco "audio" (config/filesystems.php),
    // configurable con AUDIO_STORAGE_PATH.
    // Estructura: {base}/{usuario_id}/{cancion_id}/original.ext y stems/{pista}.flac

    // Subida
    'max_upload_mb' => (int) env('AUDIO_MAX_UPLOAD_MB', 250),
    'allowed_extensions' => ['mp3', 'wav', 'flac', 'm4a', 'ogg'],

    // Si un proceso de IA se queda sin memoria (GPU o RAM), se reintenta una vez
    // tras esperar estos segundos a que se libere (App\Services\GpuMemory).
    'gpu_retry_wait' => (int) env('GPU_RETRY_WAIT', 5),

    // Motor de separación (audio-separator). Vacías = las del proyecto
    // (tools/separador, que crea instalar.bat). Admiten rutas absolutas, por
    // ejemplo un separador instalado fuera del proyecto, o relativas al proyecto.
    'separator' => [
        'bin' => env('SEPARATOR_BIN') ?: 'tools/separador/.venv/Scripts/audio-separator.exe',
        'models_dir' => env('SEPARATOR_MODELS_DIR') ?: 'tools/separador/modelos',
        // Descargar el modelo la primera vez que se usa. Vacío = solo si la carpeta
        // de modelos está dentro del proyecto (nunca se escribe en una carpeta externa).
        'auto_download' => env('SEPARATOR_AUTO_DOWNLOAD'),
        'model' => env('SEPARATOR_MODEL', 'htdemucs_6s.yaml'),
        'output_format' => env('SEPARATOR_OUTPUT_FORMAT', 'FLAC'),
        // Segundos máximos por canción antes de cancelar el proceso.
        'timeout' => (int) env('SEPARATOR_TIMEOUT', 3600),
        // Segundos sin ninguna salida nueva del proceso para darlo por colgado.
        'stall_timeout' => (int) env('SEPARATOR_STALL_TIMEOUT', 180),
    ],

    // Guitarra solista / rítmica (tools/separador/guitarras.py). Se ejecuta con el
    // Python del separador: por defecto el python.exe junto a SEPARATOR_BIN.
    'guitars' => [
        'python' => env('GUITARS_PYTHON') ?: null,
        'script' => env('GUITARS_SCRIPT') ?: 'tools/separador/guitarras.py',
        // Modelos de becruily y listra92. Vacía = tools/separador/modelos.
        'models_dir' => env('GUITARS_MODELS_DIR') ?: 'tools/separador/modelos',
        // Descargarlos la primera vez. Vacío = solo si la carpeta está dentro del proyecto.
        'auto_download' => env('GUITARS_AUTO_DOWNLOAD'),
        'timeout' => (int) env('GUITARS_TIMEOUT', 1800),
        'stall_timeout' => (int) env('GUITARS_STALL_TIMEOUT', 300),
        // Ventanas solapadas por chunk: 4 = mejor calidad; 2 = la mitad de tiempo.
        'overlap' => (int) env('GUITARS_OVERLAP', 4),
    ],

    // Opciones de "Separar guitarra solista y rítmica" en Preferencias.
    // becruily: guitarras con su modelo + solista/rítmica con el de listra92.
    // htdemucs: la guitarra que ya saca htdemucs_6s + listra92 (más rápido).
    // paneo: la guitarra de htdemucs_6s dividida por paneo (mid/side), sin modelo.
    'guitar_modes' => [
        'becruily' => 'Sí, mejor calidad (modelo de guitarra de becruily + solista/rítmica de listra92)',
        'htdemucs' => 'Sí, más rápido (guitarra de HTDemucs 6 pistas + solista/rítmica de listra92)',
        'paneo' => 'Sí, por paneo (solista al centro, rítmicas a los lados; sin modelo)',
    ],

    // Motor de acordes (tools/acordes, con su propio .venv). Las rutas vacías
    // usan las del propio proyecto. Admiten rutas absolutas o relativas al proyecto.
    'chords' => [
        'python' => env('CHORDS_PYTHON') ?: 'tools/acordes/.venv/Scripts/python.exe',
        'script' => env('CHORDS_SCRIPT') ?: 'tools/acordes/acordes.py',
        'models_dir' => env('CHORDS_MODELS_DIR') ?: 'tools/acordes/modelos',
        // btc-large (vocabulario grande: 7, maj7, m7, dim, sus...) o btc-majmin
        'model' => env('CHORDS_MODEL', 'btc-large'),
        'timeout' => (int) env('CHORDS_TIMEOUT', 900),
        'stall_timeout' => (int) env('CHORDS_STALL_TIMEOUT', 300),
        // Pistas que se mezclan para analizar (sin batería ni voz).
        'stems' => ['guitar', 'guitar_rhythm', 'guitar_lead', 'bass', 'piano', 'other'],
        // Archivo de pesos de cada modelo (para comprobar que está descargado).
        'weights' => [
            'btc-large' => 'btc_model_large_voca.pt',
            'btc-majmin' => 'btc_model.pt',
        ],
    ],

    // Afinación y transposición (tools/afinacion/afinacion.py). Usa el Python del
    // motor de acordes (librosa + pyrubberband) y el programa rubberband de
    // tools/afinacion/bin (o RUBBERBAND_BIN). Sin rubberband usa librosa (peor calidad).
    'pitch' => [
        'python' => env('PITCH_PYTHON') ?: null, // vacío = el de CHORDS_PYTHON
        'script' => env('PITCH_SCRIPT') ?: 'tools/afinacion/afinacion.py',
        'rubberband' => env('RUBBERBAND_BIN') ?: 'tools/afinacion/bin/rubberband.exe',
        'timeout' => (int) env('PITCH_TIMEOUT', 1800),
        'stall_timeout' => (int) env('PITCH_STALL_TIMEOUT', 180),
        // Rango permitido y desde dónde se avisa de que la calidad baja (sobre todo en voces).
        'max_semitones' => 12,
        'warn_semitones' => 4,
        // ±cents para considerar la canción "en 440".
        'in_tune_cents' => 5,
        // Versiones transpuestas que se guardan por canción (las más antiguas se borran).
        'cache_versions' => (int) env('PITCH_CACHE_VERSIONS', 3),
    ],

    // Motor de descargas de YouTube (tools/youtube, con su propio .venv: yt-dlp + Deno).
    'youtube' => [
        'python' => env('YOUTUBE_PYTHON') ?: 'tools/youtube/.venv/Scripts/python.exe',
        'script' => env('YOUTUBE_SCRIPT') ?: 'tools/youtube/youtube.py',
        'timeout' => (int) env('YOUTUBE_TIMEOUT', 1800),
        // Segundos sin salida nueva para dar una descarga por colgada.
        'stall_timeout' => (int) env('YOUTUBE_STALL_TIMEOUT', 180),
        // Segundos de espera entre una descarga y la siguiente (YouTube limita a
        // quien descarga muchas seguidas). 0 = sin espera.
        'delay' => (int) env('YOUTUBE_DELAY', 8),
        // Máximo de videos que se pueden importar de una vez desde una lista.
        'max_batch' => (int) env('YOUTUBE_MAX_BATCH', 1000),
        // Video (solo imagen) para verlo sincronizado en el mezclador. off = no se descarga.
        'video' => ! in_array(strtolower((string) env('YOUTUBE_VIDEO', 'on')), ['off', 'false', '0', 'no'], true),
        // Alto máximo en píxeles (360, 480, 720 o 1080).
        'video_quality' => (int) env('YOUTUBE_VIDEO_QUALITY', 720),
    ],

    // Modelos que el usuario puede elegir en sus preferencias.
    // La clave es el nombre que se pasa a audio-separator con -m.
    'models' => [
        'htdemucs_6s.yaml' => 'HTDemucs 6 pistas (voz, batería, bajo, guitarra, piano, otros)',
        'htdemucs_ft.yaml' => 'HTDemucs afinado (4 pistas: voz, batería, bajo, otros)',
        'htdemucs.yaml' => 'HTDemucs (4 pistas: voz, batería, bajo, otros)',
    ],

    // Pistas conocidas, en el orden en que se muestran, con nombre y color.
    'stems' => [
        'vocals' => ['label' => 'Voz', 'color' => '#D9668A'],
        'drums' => ['label' => 'Batería', 'color' => '#E0A23A'],
        'bass' => ['label' => 'Bajo', 'color' => '#5B8DEF'],
        'guitar' => ['label' => 'Guitarra', 'color' => '#E2603F'],
        // Nombres cortos para que quepan en la cabecera de la pista del mezclador.
        'guitar_rhythm' => ['label' => 'Rítmica', 'color' => '#D9822B'],
        'guitar_lead' => ['label' => 'Solista', 'color' => '#E04A5F'],
        'piano' => ['label' => 'Piano', 'color' => '#45B39D'],
        'other' => ['label' => 'Otros', 'color' => '#9B7FD1'],
        'instrumental' => ['label' => 'Instrumental', 'color' => '#7FA7C9'],
        // El archivo subido, tal cual (todas las canciones la tienen).
        'original' => ['label' => 'Original', 'color' => '#8C96A8'],
    ],
];
