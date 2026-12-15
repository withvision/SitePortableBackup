<?php

namespace Piwik\Plugins\SitePortableBackup\Commands;

use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\SitePortableBackup\BackupManager;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Matomo 4 ruft execute() auf. Ab Matomo 5 ist execute() final und ruft doExecute() auf.
 */
abstract class ImportCommandLogic extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('siteportablebackup:import');
        $this->setDescription('Importiert eine JSONL- oder JSONL.gz-Datei in diese Matomo-Installation');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Backup-Datei (.jsonl oder .jsonl.gz)');
        $this->addOption('idsite', null, InputOption::VALUE_REQUIRED, 'Ziel-Site. Weglassen legt eine neue Site an');
    }

    public function perform(InputInterface $input, OutputInterface $output)
    {
        $file = $this->optionString($input, 'file');
        $idSite = $this->optionInt($input, 'idsite');

        if ($file === '') {
            $output->writeln('<error>--file fehlt.</error>');
            return 1;
        }
        if (!is_file($file) || !is_readable($file)) {
            $output->writeln('<error>Backup-Datei nicht lesbar: ' . $file . '</error>');
            return 1;
        }

        $target = $idSite > 0 ? $idSite : null;
        $output->writeln('Importiere ' . $file . ($target ? ' in Site ' . $target : ' als neue Site'));

        try {
            $manager = new BackupManager();
            $newIdSite = $manager->importBackup($file, $target);
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        $output->writeln('<info>Import abgeschlossen. Site-ID: ' . $newIdSite . '</info>');
        $output->writeln('Die Berichte erscheinen erst nach dem Neuaufbau der Archive: php console core:archive');
        return 0;
    }

    private function optionString(InputInterface $input, $name)
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return '';
        }
        return trim((string) $value);
    }

    private function optionInt(InputInterface $input, $name)
    {
        $value = $input->getOption($name);
        if ($value === null || $value === '') {
            return 0;
        }
        return (int) $value;
    }
}

if (method_exists('Piwik\\Plugin\\ConsoleCommand', 'doExecute')) {
    class Import extends ImportCommandLogic
    {
        protected function doExecute(): int
        {
            return $this->perform($this->getInput(), $this->getOutput());
        }
    }
} else {
    class Import extends ImportCommandLogic
    {
        protected function execute(InputInterface $input, OutputInterface $output)
        {
            return $this->perform($input, $output);
        }
    }
}
