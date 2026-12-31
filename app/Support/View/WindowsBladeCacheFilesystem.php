<?php

namespace App\Support\View;

use Illuminate\Filesystem\Filesystem;

/** This filesystem is injected into the Blade compiler only. */
class WindowsBladeCacheFilesystem extends Filesystem
{
    public function replace($path, $content, $mode = null)
    {
        (new AtomicBladeCacheWriter())->replace($path, $content, $mode);
    }
}
