<?php

namespace Padmission\DataLens\Plugin\Concerns;

use InvalidArgumentException;

trait HasModelDirectoriesConfiguration
{
    protected array $modelDirectories = [];

    /**
     * Set the directories where models should be discovered.
     *
     * @param  array<string>  $directories  Array of directory paths relative to the Laravel base path
     *
     * @throws InvalidArgumentException
     *
     * @example
     * ->modelDirectories(['app/Models', 'domain/Models', 'src/Domain'])
     */
    public function modelDirectories(array $directories): static
    {
        $validDirectories = array_filter($directories, function (string $directory): true {
            if ($directory === '' || $directory === '0') {
                throw new InvalidArgumentException(__('data-lens::data-lens.exceptions.model_directory_empty'));
            }

            if (str_contains($directory, '..')) {
                throw new InvalidArgumentException(__('data-lens::data-lens.exceptions.model_directory_security'));
            }

            return true;
        });

        $this->modelDirectories = array_merge($this->modelDirectories, $validDirectories);

        return $this;
    }

    /**
     * Get the configured model directories.
     *
     * @return array<string>
     */
    public function getModelDirectories(): array
    {
        return empty($this->modelDirectories) ? [app_path('Models')] : array_values(array_unique($this->modelDirectories));
    }
}
