<?php

namespace Dev\Cli\Commands;

class InitCommand extends BaseCommand
{
    protected static $defaultName = 'test:init';

    protected function configure()
    {
        $this
        ->setAliases(['init'])
        ->setDescription(
            'Installs the dev dependencies.'
        );
    }

    protected function execute($input, $output)
    {
        $loaderPath = $this->root . '/dev/vendor/autoload.php';

        // If autoloader is missing, run composer update
        if (!file_exists($loaderPath)) {
            $output->writeln('<info>Autoloader missing. Running composer update, please wait...</info>');
            chdir($this->root . '/dev');
            exec('composer update 2>&1', $lines);
            foreach ($lines as $line) {
                $output->writeln($line);
            }
            chdir($this->root);
        }

        $output->writeln('<info>Dev dependencies are installed.</info>');

        return static::SUCCESS;
    }
}
