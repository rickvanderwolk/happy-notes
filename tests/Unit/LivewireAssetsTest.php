<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Livewire serves its published script when there is one, also when it belongs to an older
 * version than the installed package. Composer publishes it again after every install.
 */
class LivewireAssetsTest extends TestCase
{
    public function test_published_livewire_script_belongs_to_the_installed_version(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (['manifest.json', 'livewire.js', 'livewire.min.js'] as $file) {
            $this->assertFileEquals(
                $root . '/vendor/livewire/livewire/dist/' . $file,
                $root . '/public/vendor/livewire/' . $file,
                'Run composer dump-autoload to publish the Livewire assets again.'
            );
        }
    }
}
