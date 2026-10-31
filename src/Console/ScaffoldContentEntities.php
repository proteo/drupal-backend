<?php

namespace Proteo\DrupalBackend\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Content\EntityClassScaffolder;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;

#[Signature('drupal:scaffold-content-entities {type?* : Scaffold only these content type keys}')]
#[Description('Create a starter Entity class for each declared content type that has none')]
class ScaffoldContentEntities extends Command
{
    private string $namespace;

    public function handle(Descriptor $descriptor, EntityClassScaffolder $scaffolder, EntityClassResolver $resolver, Filesystem $files): int
    {
        $this->namespace = $resolver->namespace();

        $keys = array_values(array_unique($this->argument('type')));

        // An unknown key would otherwise scaffold part of what was asked for and look like success.
        $unknown = array_values(array_diff($keys, array_keys($descriptor->contentTypes)));

        if ($unknown !== []) {
            $this->components->error(sprintf('Unknown content type [%s]. Declared content types: %s.', implode(', ', $unknown), implode(', ', array_keys($descriptor->contentTypes))));

            return self::FAILURE;
        }

        $types = $keys === [] ? $descriptor->contentTypes : array_intersect_key($descriptor->contentTypes, array_flip($keys));

        foreach ($types as $type) {
            $this->scaffold($type, $scaffolder, $files);
        }

        return self::SUCCESS;
    }

    private function scaffold(ContentType $type, EntityClassScaffolder $scaffolder, Filesystem $files): void
    {
        if (! $scaffolder->canScaffold($type)) {
            $this->components->warn("Skipped [$type->key]: the bundle [$type->bundle] cannot be a class name.");

            return;
        }

        foreach ($scaffolder->existingCandidates($type) as $existing) {
            if ($files->exists($this->path($existing)) || class_exists($existing)) {
                $this->components->warn("Skipped [$type->key]: $existing already exists.");

                return;
            }
        }

        $class = $scaffolder->targetClass($type);
        $path = $this->path($class);

        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $scaffolder->source($type, $class));

        $this->components->info("Created [$type->key]: ".Str::after($path, base_path().DIRECTORY_SEPARATOR));
    }

    /**
     * Where PSR-4 puts the class: the project's entity namespace is `app/Content`.
     */
    private function path(string $class): string
    {
        return app_path('Content/'.str_replace('\\', '/', Str::after($class, $this->namespace.'\\')).'.php');
    }
}
