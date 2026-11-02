<?php

namespace Proteo\DrupalBackend\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Proteo\DrupalBackend\Content\EntityClassResolver;
use Proteo\DrupalBackend\Descriptor\Descriptor;

#[Signature('drupal:scaffold-destination {destination?* : Scaffold only these destinations} {--name= : Class name for a further endpoint on one destination}')]
#[Description('Create a starter Upload class for each declared destination that has none')]
class ScaffoldDestination extends Command
{
    public function handle(Descriptor $descriptor, EntityClassResolver $resolver, Filesystem $files): int
    {
        $declared = array_keys($descriptor->destinations);

        if ($declared === []) {
            $this->components->error('No destinations are declared. Add a `destinations` entry to config/drupal.php first (the shipped file shows an example).');

            return self::FAILURE;
        }

        $names = array_values(array_unique($this->argument('destination')));

        // An unknown name would otherwise scaffold part of what was asked for and look like success.
        if (($unknown = array_values(array_diff($names, $declared))) !== []) {
            $this->components->error(sprintf('Unknown destination [%s]. Declared destinations: %s.', implode(', ', $unknown), implode(', ', $declared)));

            return self::FAILURE;
        }

        $class = $this->option('name');

        if ($class !== null && count($names) !== 1) {
            $this->components->error('--name needs exactly one destination argument.');

            return self::FAILURE;
        }

        if ($class !== null && preg_match('/^[A-Z][A-Za-z0-9]*$/', $class) !== 1) {
            $this->components->error("[$class] cannot be a class name; use StudlyCase letters and digits.");

            return self::FAILURE;
        }

        // Next to the entity classes: App\Content -> App\Uploads.
        $namespace = (str_contains($resolver->namespace(), '\\') ? Str::beforeLast($resolver->namespace(), '\\') : $resolver->namespace()).'\\Uploads';

        foreach ($names === [] ? $declared : $names as $name) {
            $this->scaffold($name, $class ?? Str::studly($name).'Upload', $namespace, $files);
        }

        return self::SUCCESS;
    }

    private function scaffold(string $destination, string $class, string $namespace, Filesystem $files): void
    {
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $class) !== 1) {
            $this->components->warn("Skipped [$destination]: [$class] cannot be a class name; use --name.");

            return;
        }

        // PSR-4: the project's root namespace is `app/`.
        $path = app_path('Uploads/'.$class.'.php');

        if ($files->exists($path) || class_exists("$namespace\\$class")) {
            $this->components->warn("Skipped [$destination]: $namespace\\$class already exists.");

            return;
        }

        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $this->source($destination, $class, $namespace));

        $this->components->info("Created [$destination]: ".Str::after($path, base_path().DIRECTORY_SEPARATOR));
    }

    private function source(string $destination, string $class, string $namespace): string
    {
        $name = var_export($destination, true);

        return <<<PHP
        <?php

        namespace $namespace;

        use Proteo\DrupalBackend\Upload\Attributes\Destination;
        use Proteo\DrupalBackend\Upload\Attributes\Resource;
        use Proteo\DrupalBackend\Upload\Fields\Field;
        use Proteo\DrupalBackend\Upload\Upload;

        /**
         * Creates content in the `$destination` destination: `\$upload->send(\$request->validated())`.
         * The content type, its fields and the Drupal user's permissions are yours to set up in code.
         */
        #[Destination($name)]
        // `type` is the JSON:API resource type, e.g. 'node--submission'. Set `path` only if JSON:API Extras moved the resource.
        #[Resource(type: 'TODO', path: null)]
        final class $class extends Upload
        {
            /**
             * Input key => the Drupal field it goes to (the key itself when no name is given).
             * Import the kinds you use from Proteo\DrupalBackend\Upload\Fields.
             *
             * @return array<string, Field>
             */
            protected function fields(): array
            {
                return [
                    // 'name' => new Text('title'),
                    // 'email' => new Text,
                    // 'bio' => new Formatted('basic_html', 'field_bio'),
                    // 'photo' => new File('field_photo'),
                    // 'attachments' => new Files('field_attachments'),
                    // 'book' => new Reference('node--book', 'field_book'),
                    // 'tags' => new Reference('taxonomy_term--tags', 'field_tags', many: true),
                ];
            }
        }

        PHP;
    }
}
