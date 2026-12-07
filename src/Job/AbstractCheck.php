<?php declare(strict_types=1);

namespace EasyAdmin\Job;

use Common\Job\Exception\RuntimeException;
use Omeka\Job\AbstractJob;

/**
 * Logging copied in BulkImport.
 * @see \BulkImport\Processor\CheckTrait
 */
abstract class AbstractCheck extends AbstractJob
{
    /**
     * Limit for the loop to avoid heavy sql requests.
     *
     * @var int
     */
    const SQL_LIMIT = 100;

    /**
     * Higher limit for read-only operations (no entity modifications).
     *
     * @var int
     */
    const SQL_LIMIT_LARGE = 1000;

    /**
     * @var \Omeka\Api\Manager
     */
    protected $api;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connectionDbal;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connectionOrm;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var \Laminas\Mvc\I18n\Translator
     */
    protected $translator;

    /**
     * @var \Doctrine\ORM\EntityRepository
     */
    protected $itemRepository;

    /**
     * @var \Doctrine\ORM\EntityRepository
     */
    protected $mediaRepository;

    /**
     * @var \Doctrine\ORM\EntityRepository
     */
    protected $resourceRepository;

    /**
     * @var array
     */
    protected $config;

    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var string
     */
    protected $filepath;

    /**
     * @var resource|false
     */
    protected $handle;

    /**
     * Writer of the module Spreadsheet, used when it is available.
     *
     * @var \Spreadsheet\Stdlib\Writer|null
     */
    protected $outputWriter;

    /**
     * Types of the columns for the module Spreadsheet, by column key.
     *
     * @var array
     */
    protected $columnTypes = [
        'item' => 'item',
        'media' => 'media',
        'resource' => 'resource',
        'value_annotation' => 'resource',
        'media_count' => 'number',
        'size' => 'number',
        'real_size' => 'number',
    ];

    /**
     * Default options for output (tsv).
     *
     * @var array
     */
    protected $options = [
        'delimiter' => "\t",
        'enclosure' => 0,
        'escape' => 0,
    ];

    /**
     * List of columns keys and labels for the output spreadsheet.
     *
     * @var array
     */
    protected $columns = [];

    /**
     * List of translatable columns.
     *
     * @var array
     */
    protected $columnsTranslatable = [];

    public function perform(): void
    {
        $services = $this->getServiceLocator();

        // The reference id is the job id for now.
        $referenceIdProcessor = new \Laminas\Log\Processor\ReferenceId();
        $referenceIdProcessor->setReferenceId('easy-admin/check/job_' . $this->job->getId());

        $this->logger = $services->get('Omeka\Logger');
        $this->logger->addProcessor($referenceIdProcessor);
        $this->api = $services->get('ControllerPluginManager')->get('api');
        $this->translator = $services->get('MvcTranslator');
        $this->entityManager = $services->get('Omeka\EntityManager');
        // These two connections are not the same in doctrine.
        $this->connectionDbal = $services->get('Omeka\Connection');
        $this->connectionOrm = $this->entityManager->getConnection();
        $this->connection = $this->connectionDbal;
        $this->resourceRepository = $this->entityManager->getRepository(\Omeka\Entity\Resource::class);
        $this->itemRepository = $this->entityManager->getRepository(\Omeka\Entity\Item::class);
        $this->mediaRepository = $this->entityManager->getRepository(\Omeka\Entity\Media::class);
        $this->config = $services->get('Config');
        $this->basePath = $this->config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');

        $this->initializeOutput();

        $process = $this->getArg('process');
        if ($process) {
            $this->logger->notice(
                'Starting "{process}".', // @translate
                ['process' => $process]
            );
        }
    }

    /**
     * Prepare an output file.
     *
     * @todo Use a temporary file and copy result at the end of the process.
     *
     * @return self
     */
    protected function initializeOutput()
    {
        if (empty($this->columns)) {
            return $this;
        }

        $services = $this->getServiceLocator();
        if ($services->has('Spreadsheet\Registry')) {
            $columns = [];
            foreach ($this->columns as $key => $label) {
                $columns[] = [
                    'key' => $key,
                    'label' => $label,
                    'type' => $this->columnTypes[$key] ?? 'text',
                    'header' => $this->translator->translate($label),
                ];
            }
            $process = (string) $this->getArg('process', '');
            $this->outputWriter = $services->get('Spreadsheet\Registry')
                ->createWriter('EasyAdmin', $process ?: 'check', $columns, $this->job, 'report', $process ?: null);
            return $this;
        }

        $this->prepareFilename();

        $this->handle = fopen($this->filepath, 'w+');
        if (!$this->handle) {
            throw new RuntimeException(
                'Unable to open output: {error}.', // @translate
                ['error' => error_get_last()['message'] ?? 'unknown error']
            );
        }

        // Prepend the utf-8 bom.
        fwrite($this->handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

        if ($this->options['enclosure'] === 0) {
            $this->options['enclosure'] = "\0";
        }
        if ($this->options['escape'] === 0) {
            $this->options['escape'] = '';
        }

        $row = [];
        foreach ($this->columns as $column) {
            $row[] = $this->translator->translate($column);
        }
        $this->writeRow($row);

        return $this;
    }

    /**
     * Fill a row (tsv) in the output file.
     */
    protected function writeRow(array $row): \EasyAdmin\Job\AbstractCheck
    {
        static $columnKeys;
        static $total = 0;

        if (!$this->handle && !$this->outputWriter) {
            return $this;
        }

        ++$total;
        if ($total === 1048577) {
            $this->logger->err(
                'The spreadsheet has more than 1048576 messages, so it will be truncated when opened in LibreOffice or Excel.', // @translate
            );
        }

        if ($columnKeys === null) {
            $columnKeys = array_fill_keys(array_keys($this->columns), null);
        }

        // Order row according to the columns when associative array.
        if (array_values($row) !== $row) {
            $row = array_replace($columnKeys, array_intersect_key($row, $columnKeys));
        }

        foreach ($this->columnsTranslatable as $translatable) {
            if (!empty($row[$translatable])) {
                $row[$translatable] = $this->translator->translate($row[$translatable]);
            }
        }

        if ($this->outputWriter) {
            $this->outputWriter->writeRow($row);
        } else {
            fputcsv($this->handle, $row, $this->options['delimiter'], $this->options['enclosure'], $this->options['escape']);
        }
        return $this;
    }

    /**
     * Finalize the output file.
     *
     * @return self
     */
    protected function finalizeOutput()
    {
        if (empty($this->columns)) {
            return $this;
        }

        if ($this->outputWriter) {
            $meta = $this->outputWriter->close();
            $url = $this->getServiceLocator()->get('ViewHelperManager')->get('url')(
                'admin/spreadsheet/output',
                ['module' => 'EasyAdmin', 'file' => $meta['file']]
            );
            $this->logger->notice(
                'Results are available in this table ({count} rows): {url}.', // @translate
                ['count' => $meta['rows'], 'url' => $url]
            );
            $this->outputWriter = null;
            return $this;
        }

        if (!$this->handle) {
            return $this;
        }
        fclose($this->handle);
        $this->handle = null;
        $this->messageResultFile();
        return $this;
    }

    /**
     * Remove the partial output file when the job fails before finalizing it.
     */
    public function __destruct()
    {
        if (is_resource($this->handle)
            && $this->job->getStatus() !== \Omeka\Entity\Job::STATUS_STOPPING
        ) {
            fclose($this->handle);
            @unlink($this->filepath);
        }
    }

    /**
     * Add a  message with the url to the file.
     *
     * @return self
     */
    protected function messageResultFile()
    {
        // The directory "files/check" is protected, so the file is downloaded
        // via the controller.
        $url = $this->getServiceLocator()->get('ViewHelperManager')->get('url')(
            'admin/easy-admin/default',
            ['controller' => 'check-and-fix', 'action' => 'download'],
            ['query' => ['file' => basename($this->filepath)]]
        );
        $this->logger->notice(
            'Results are available in this spreadsheet: {url}.', // @translate
            ['url' => $url]
        );
        return $this;
    }

    /**
     * Create the unique file name compatible on various os.
     *
     * Note: the destination dir is created during install.
     *
     * @return self
     */
    protected function prepareFilename()
    {
        $destinationDir = $this->basePath . '/check';

        $label = $this->getArg('process', '');
        $base = preg_replace('/[^A-Za-z0-9]/', '_', $label);
        $base = $base ? substr(preg_replace('/_+/', '_', $base), 0, 30) . '-' : '';
        $date = (new \DateTime())->format('Ymd-His');
        $extension = 'tsv';

        // Avoid issue on very big base.
        $i = 0;
        do {
            $filename = sprintf('%s%s%s.%s', $base, $date, $i ? '-' . $i : '', $extension);
            $filePath = $destinationDir . '/' . $filename;
            if (!file_exists($filePath)) {
                try {
                    $result = @touch($filePath);
                } catch (\Throwable $e) {
                    throw new RuntimeException(
                        'Error when saving "{filename}" (temp file: "{tempfile}"): {exception}', // @translate
                        ['filename' => $filename, 'tempfile' => $filePath, 'exception' => $e],
                        0,
                        $e
                    );
                }

                if (!$result) {
                    throw new RuntimeException(
                        'Error when saving "{filename}" (temp file: "{tempfile}"): {error}', // @translate
                        ['filename' => $filename, 'tempfile' => $filePath, 'error' => error_get_last()['message'] ?? 'unknown error']
                    );
                }

                break;
            }
        } while (++$i);

        $this->filepath = $filePath;
        return $this;
    }

    /**
     * Get translated Yes/No strings.
     *
     * @return array ['yes' => string, 'no' => string]
     */
    protected function getYesNo(): array
    {
        return [
            'yes' => $this->translator->translate('Yes'), // @translate
            'no' => $this->translator->translate('No'), // @translate
        ];
    }

    /**
     * Return the list of sub-tables of `resource` that currently exist, mapped
     * to their entity class (the value stored in `resource_type`).
     *
     * Each entry is `table => entityClass`. Tables added by optional modules
     * (Annotate, DigitalObject) are included only when their table exists.
     *
     * @return array<string,string>
     */
    protected function getResourceSubTables(): array
    {
        static $tables;
        if ($tables !== null) {
            return $tables;
        }

        $candidates = [
            'item' => \Omeka\Entity\Item::class,
            'item_set' => \Omeka\Entity\ItemSet::class,
            'media' => \Omeka\Entity\Media::class,
            'value_annotation' => 'Omeka\\Entity\\ValueAnnotation',
            'annotation' => 'Annotate\\Entity\\Annotation',
            'digital_object' => 'DigitalObject\\Entity\\DigitalObject',
        ];

        $tables = [];
        foreach ($candidates as $table => $class) {
            try {
                $this->connection->executeQuery(sprintf('SELECT 1 FROM `%s` LIMIT 1', $table));
                $tables[$table] = $class;
            } catch (\Throwable $e) {
                // Table absent: skip silently.
            }
        }
        return $tables;
    }

    /**
     * Check if a module is active.
     *
     * @param string $module
     * @return bool
     */
    protected function isModuleActive(string $module): bool
    {
        $services = $this->getServiceLocator();
        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule($module);
        return $module
            && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE;
    }

    /**
     * Check or create the destination folder.
     *
     * @param string $dirPath Absolute path.
     * @return string|null
     */
    protected function checkDestinationDir($dirPath): ?string
    {
        // The backup directory is protected from a direct web access.
        return $this->getServiceLocator()->get('Common\DirectoryManager')
            ->checkDestinationDir($dirPath, basename($dirPath) === 'backup');
    }
}
