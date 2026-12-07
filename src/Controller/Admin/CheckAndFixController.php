<?php declare(strict_types=1);

namespace EasyAdmin\Controller\Admin;

use Common\Stdlib\PsrMessage;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;

class CheckAndFixController extends AbstractActionController
{
    /**
     * Color of the admin interface of a test copy.
     */
    const TEST_BOARD_COLOR = '#8b1a1a';

    /**
     * Color of the admin interface of a preprod copy.
     */
    const PREPROD_BOARD_COLOR = '#1a4b8b';

    /**
     * Setting that keeps the values of the production before an adaptation.
     */
    const SETTING_SNAPSHOT = 'easyadmin_settings_production';

    /**
     * Settings saved before an adaptation, so the production can be restored.
     */
    const SNAPSHOT_SETTINGS = [
        'installation_title',
        'easyadmin_admin_color',
        'easyadmin_display_exception',
        'easyadmin_mail_test_copy',
        'easyadmin_mail_redirect_to',
        'easyadmin_local_store_base_uri',
        'easyadmin_local_store_fake_images',
        'analyticssnippet_inline_public',
        'analyticssnippet_inline_admin',
        'analyticssnippetpiwik_tracker_url',
        'analyticssnippetpiwik_site_id',
        'analyticssnippetpiwik_token_auth',
        'scripto_apiurl',
        'imageserver_base_url',
        'oaipmhrepository_namespace_id',
    ];

    /**
     * Site settings saved before an adaptation.
     */
    const SNAPSHOT_SITE_SETTINGS = [
        'analyticssnippet_inline_public',
        'analyticssnippet_inline_admin',
    ];

    /**
     * Processes quick enough to run in the web process, with instant feedback.
     *
     * They are dispatched as jobs anyway, so the job log and history are kept,
     * but with the synchronous strategy, so they do not need the php-cli and
     * the result is displayed immediately. Only processes doing bounded sql or
     * looping on a fixed list (tables, stalled jobs) belong here: anything
     * looping on resources or files must stay a background job.
     */
    const QUICK_PROCESSES = [
        'db_job_check',
        'db_job_fix',
        'db_job_fix_all',
        'db_session_check',
        'db_log_check',
        'db_customvocab_missing_itemsets_check',
        'db_customvocab_missing_itemsets_clean',
        'db_resource_orphans_check',
        'db_resource_orphans_fix',
    ];

    /**
     * Enable the settings enhancements (filter and section navigation), from
     * the button added on the settings pages when they are disabled.
     */
    public function enableSettingsEnhancementsAction()
    {
        $request = $this->getRequest();
        if ($request->isPost()) {
            $validator = new \Laminas\Validator\Csrf(['name' => 'easyadmin_enable_enhancements']);
            if ($validator->isValid((string) $request->getPost('csrf'))) {
                $this->settings()->set('easyadmin_settings_enhancements', true);
                $this->messenger()->addSuccess('The settings filter is now enabled.'); // @translate
            } else {
                $this->messenger()->addError('Invalid or expired CSRF token.'); // @translate
            }
        }
        $referer = $request->getHeader('Referer');
        return $this->redirect()->toUrl($referer
            ? $referer->getFieldValue()
            : $this->url()->fromRoute('admin'));
    }

    /**
     * Download a result file of a check, stored in the protected "files/check".
     */
    public function downloadAction()
    {
        $filename = basename((string) $this->params()->fromQuery('file'));
        if (!preg_match('~^[\w.-]+\.(tsv|csv|ods)$~', $filename)) {
            throw new \Omeka\Mvc\Exception\NotFoundException();
        }

        $config = $this->getEvent()->getApplication()->getServiceManager()->get('Config');
        $baseDir = ($config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files')) . '/check';
        $contentTypes = [
            'tsv' => 'text/tab-separated-values',
            'csv' => 'text/csv',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        ];
        $response = $this->sendFilePrivate($baseDir . '/' . $filename, $baseDir, [
            'content_type' => $contentTypes[pathinfo($filename, PATHINFO_EXTENSION)],
        ]);
        if (!$response) {
            throw new \Omeka\Mvc\Exception\NotFoundException();
        }
        return $response;
    }

    public function indexAction()
    {
        /** @var \EasyAdmin\Form\CheckAndFixForm $form */
        $form = $this->getForm(\EasyAdmin\Form\CheckAndFixForm::class);
        $view = new ViewModel([
            'form' => $form,
        ]);

        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $view;
        }

        $params = $request->getPost();

        $form->init();
        $form->setData($params);
        if (!$form->isValid()) {
            $this->messenger()->addErrors($form->getMessages());
            return $view;
        }

        $params = $form->getData();
        unset($params['csrf']);

        // Only first process is managed.
        $process = null;
        foreach ($params as $value) {
            if (is_array($value) && !empty($value['process'])) {
                $process = $value['process'];
                break;
            }
        }

        if (empty($process)) {
            $this->messenger()->addWarning('No process submitted.'); // @translate
            return $view;
        }

        /** @var \Omeka\Mvc\Controller\Plugin\JobDispatcher $dispatcher */
        $job = null;
        $dispatcher = $this->jobDispatcher();
        // A quick process runs in the web process for an instant feedback; the
        // other ones are dispatched in background with the default strategy.
        $isQuick = in_array($process, self::QUICK_PROCESSES, true);
        // The messenger strategy displays the log of the job on the page.
        $strategy = $isQuick
            ? $this->getEvent()->getApplication()->getServiceManager()
                ->get('Common\Job\DispatchStrategy\SynchronousMessenger')
            : null;
        $defaultParams = [
            'process' => $process,
            'entity_types' => $params['files_checkfix']['entity_types'] ?? ['media'],
        ];

        switch ($process) {
            case 'files_excess_check_full':
                $defaultParams['include_derivatives'] = true;
                // no break
            case 'files_excess_check':
            case 'files_excess_move':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileExcess::class, $defaultParams + ($params['files_checkfix']['files_excess'] ?? []));
                break;
            case 'files_missing_check_full':
                $params['files_checkfix']['files_missing']['include_derivatives'] = true;
                // no break
            case 'files_missing_check':
            case 'files_missing_fix':
            case 'files_missing_fix_db':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileMissing::class, $defaultParams + $params['files_checkfix']['files_missing']);
                break;
            case 'files_derivative':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileDerivative::class, $defaultParams + $params['files_checkfix']['files_derivative']);
                break;
            case 'files_derivative_file_system':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileDerivativeFileSystem::class, $defaultParams + $params['files_checkfix']['files_derivative_file_system']);
                break;
            case 'files_media_no_original':
            case 'files_media_no_original_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileMediaNoOriginal::class, $defaultParams);
                break;
            case 'dirs_excess':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DirExcess::class, $defaultParams);
                break;
            case 'files_size_check':
            case 'files_size_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileSize::class, $defaultParams);
                break;
            case 'files_hash_check':
            case 'files_hash_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileHash::class, $defaultParams);
                break;
            case 'files_storage_check':
            case 'files_storage_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileStorage::class, $defaultParams);
                break;
            case 'files_media_type_check':
            case 'files_media_type_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileMediaType::class, $defaultParams);
                break;
            case 'files_dimension_check':
            case 'files_dimension_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\FileDimension::class, $defaultParams);
                break;
            case 'media_position_check':
            case 'media_position_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\MediaPosition::class, $defaultParams);
                break;
            case 'db_resource_invalid_check':
            case 'db_resource_invalid_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbResourceInvalid::class, $defaultParams);
                break;
            case 'db_loop_save':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbLoopResources::class, $defaultParams + $params['resource_values']['db_loop_save']);
                break;
            case 'db_resource_incomplete_check':
            case 'db_resource_incomplete_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbResourceIncomplete::class, $defaultParams);
                break;
            case 'db_resource_orphans_check':
            case 'db_resource_orphans_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbResourceOrphans::class, $defaultParams, $strategy);
                break;
            case 'db_item_no_value':
            case 'db_item_no_value_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbItemNoValue::class, $defaultParams);
                break;
            case 'db_utf8_encode_check':
            case 'db_utf8_encode_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbUtf8Encode::class, $defaultParams + $params['resource_values']['db_utf8_encode']);
                break;
            case 'db_value_clean_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbValueClean::class, $defaultParams + $params['resource_values']['db_value_clean']);
                break;
            case 'db_resource_title_check':
            case 'db_resource_title_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbResourceTitle::class, $defaultParams + $params['resource_values']['db_resource_title']);
                break;
            case 'db_item_primary_media_check':
            case 'db_item_primary_media_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbItemPrimaryMedia::class, $defaultParams);
                break;
            case 'db_value_annotation_template_check':
            case 'db_value_annotation_template_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbValueAnnotationTemplate::class, $defaultParams);
                break;
            case 'db_job_check':
            case 'db_job_fix':
            case 'db_job_fix_all':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbJob::class, $defaultParams, $strategy);
                break;
            case 'db_session_check':
            case 'db_session_clean':
            case 'db_session_recreate':
                // The session of the current user is kept when the table is
                // recreated. The id is removed from the job args by the job as
                // soon as it starts.
                $sessionArgs = $process === 'db_session_recreate'
                    ? ['session_id' => (string) session_id()]
                    : [];
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbSession::class, $defaultParams + $params['database']['db_session'] + $sessionArgs, $strategy);
                break;
            case 'db_log_check':
            case 'db_log_clean':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbLog::class, $defaultParams + $params['database']['db_log'], $strategy);
                break;
            case 'db_customvocab_missing_itemsets_check':
            case 'db_customvocab_missing_itemsets_clean':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\DbCustomVocabMissingItemSets::class, $defaultParams + $params['database']['db_customvocab_missing_itemsets'], $strategy);
                break;
            case 'theme_templates_check':
            case 'theme_templates_fix':
                $job = $dispatcher->dispatch(\EasyAdmin\Job\ThemeTemplate::class, $defaultParams + $params['themes']['theme_templates'] + $params['themes']['theme_templates_warn']);
                break;
            case 'install_check':
                // TODO Make theses tasks available separately, in particular for a whole check.
                $this->checkInstall();
                break;
            case 'settings_environment_check':
                $this->checkSettingsEnvironment(
                    (string) ($params['system']['settings_environment']['mode'] ?? ''),
                    !empty($params['system']['settings_environment']['include_empty'])
                );
                break;
            case 'security_check':
                // The anonymous api probe is the only slow part of the audit
                // (two http requests to this install), so it is optional.
                $this->checkSecurity(!empty($params['security']['audit']['probe_api']));
                break;
            case 'security_htaccess_fix':
                $this->fixSecurityHtaccess();
                break;
            case 'cache_check':
            case 'cache_fix':
                $this->checkCache($params['system']['cache'], $process === 'cache_fix');
                break;
            case 'mail_check':
                $this->checkMail($params['system']['mail'] ?? []);
                break;
            case 'phpcli_check':
                $this->checkPhpCli();
                break;
            case 'phpcli_test_job':
                $this->testPhpCliJob();
                break;
            case 'db_fulltext_index':
                $job = $dispatcher->dispatch(\Omeka\Job\IndexFulltextSearch::class);
                break;
            case 'db_orphan_tables_check':
                $this->checkOrphanTables();
                break;
            case 'db_indexes_check':
                $this->checkDatabaseIndexes(false);
                break;
            case 'db_indexes_fix':
                $job = $this->checkDatabaseIndexes(true);
                break;
            default:
                $eventManager = $this->getEventManager();
                $args = $eventManager->prepareArgs([
                    'process' => $process,
                    'params' => $params,
                    'job' => null,
                    'args' => [],
                ]);
                $eventManager->trigger('easyadmin.job', $this, $args);
                $jobClass = $args['job'];
                if ($jobClass) {
                    $job = $dispatcher->dispatch($jobClass, $args['args']);
                } else {
                    $this->messenger()->addError(new PsrMessage(
                        'Unknown process "{process}"', // @translate
                        ['process' => $process]
                    ));
                }
                break;
        }

        if ($job) {
            $urlPlugin = $this->url();
            $message = new PsrMessage(
                $isQuick
                    // A quick process is already finished when the page is
                    // rendered, so its messages are displayed above.
                    ? 'Process done (job {link_job}#{job_id}{link_end}, {link_log}logs{link_end}).' // @translate
                    : 'Processing checks in background (job {link_job}#{job_id}{link_end}, {link_log}logs{link_end}).', // @translate
                [
                    'link_job' => sprintf('<a href="%s">', htmlspecialchars($urlPlugin->fromRoute('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                    'job_id' => $job->getId(),
                    'link_end' => '</a>',
                    'link_log' => class_exists('Log\Module', false)
                        ? sprintf('<a href="%1$s">', htmlspecialchars($urlPlugin->fromRoute('admin/default', ['controller' => 'log'], ['query' => ['job_id' => $job->getId()]])))
                        : sprintf('<a href="%1$s" target="_blank" rel="noopener noreferrer">', htmlspecialchars($urlPlugin->fromRoute('admin/id', ['controller' => 'job', 'action' => 'log', 'id' => $job->getId()]))),
                ]
            );
            $message->setEscapeHtml(false);
            $this->messenger()->addSuccess($message);
        }

        // Reset the form after a submission.
        $form = $this->getForm(\EasyAdmin\Form\CheckAndFixForm::class);
        return $view
            ->setVariable('form', $form);
    }

    protected function checkCache(array $options, bool $fix): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger  */
        $messenger = $this->messenger();

        if (empty($options['type'])) {
            $messenger->addWarning('No type of cache selected.'); // @translate
            return;
        }

        if (in_array('doctrine', $options['type'])) {
            // Get the entity manager without factory.
            /** @var \Doctrine\ORM\EntityManager $entityManager */
            $services = $this->getEvent()->getApplication()->getServiceManager();
            $entityManager = $services->get('Omeka\EntityManager');
            $cache = $entityManager->getConfiguration()->getMetadataCache();
            if ($cache) {
                if (!$fix) {
                    $messenger->addNotice('The application cache of Symfony Doctrine is available.'); // @translate
                } else {
                    $result = false;
                    if (method_exists($cache, 'clear')) {
                        $result = $cache->clear();
                    } elseif (method_exists($cache, 'deleteAll')) {
                        $result = $cache->deleteAll();
                    }
                    if ($result) {
                        $messenger->addSuccess('The application cache of Symfony Doctrine was reset.'); // @translate
                    } else {
                        $messenger->addWarning('The application cache of Symfony Doctrine cannot be reset.'); // @translate
                    }
                }
            } else {
                $messenger->addNotice('The application cache of Symfony Doctrine is disabled.'); // @translate
            }
        }

        if (in_array('code', $options['type'])) {
            $hasCache = function_exists('opcache_reset');
            if ($hasCache) {
                $result = @opcache_get_status(false);
                if (!$result) {
                    $messenger->addWarning('An issue occurred when checking status of "opcache" or the status is not enabled.'); // @translate
                } else {
                    /*
                    $resultConfig = @opcache_get_configuration();
                    $json = json_encode($resultConfig, 448);
                    $msg = new PsrMessage(nl2br(htmlspecialchars($json === false ? '{}' : $json, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_XHTML)));
                    $msg->setEscapeHtml(false);
                    $messenger->addSuccess($msg);
                    */
                    $json = json_encode($result, 448);
                    $msg = new PsrMessage(nl2br(htmlspecialchars($json === false ? '{}' : $json, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_XHTML)));
                    $msg->setEscapeHtml(false);
                    $messenger->addSuccess($msg);
                }
                if ($fix) {
                    $result = opcache_reset();
                    if ($result) {
                        $messenger->addSuccess('The cache "opcache" was reset.'); // @translate
                    } else {
                        $messenger->addWarning('The cache "opcache" is disabled.'); // @translate
                    }
                }
            } else {
                $messenger->addWarning('The php extension "opcache" is not available.'); // @translate
            }
        }

        if (in_array('data', $options['type'])) {
            $hasCache = function_exists('apcu_clear_cache');
            if ($hasCache) {
                $result = @apcu_cache_info(true);
                if (!$result) {
                    $messenger->addWarning('An issue occurred when checking status of "apcu" or the status is disabled.'); // @translate
                } else {
                    $json = json_encode($result, 448);
                    $msg = new PsrMessage(nl2br(htmlspecialchars($json === false ? '{}' : $json, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_XHTML)));
                    $msg->setEscapeHtml(false);
                    $messenger->addSuccess($msg);
                }
                if ($fix) {
                    apcu_clear_cache();
                    $messenger->addSuccess('The cache "apcu" was reset.'); // @translate
                }
            } else {
                $messenger->addWarning('The php extension "apcu" is not available.'); // @translate
            }
        }

        if (in_array('path', $options['type'])
            && $fix
        ) {
            @clearstatcache(true);
            $messenger->addSuccess('The cache of real paths was reset.'); // @translate
        }
    }

    protected function checkInstall(): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger  */
        $messenger = $this->messenger();

        // Get the installer without factory.
        /** @var \Omeka\Installation\Installer $installer */
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $installer = $services->get('Omeka\Installer');
        $result = $installer->preInstall();
        if ($result) {
            $messenger->addSuccess('Install tasks were run without errors.'); // @translate
        } else {
            $messenger->addErrors($installer->getErrors());
        }

        if (!extension_loaded('intl')) {
            $messenger->addWarning(
                'The php extension "intl" is not available. It is recommended to install it to translate dates.' // @translate
            );
        }

        $this->checkDatabaseIndexes(true);
        $this->checkPhpCli(false);
        $this->messenger()->addNotice('The PHP-CLI was checked without running a job, so the check of the background jobs is not complete: run the task "Test job" of the background jobs to check them fully.'); // @translate
        $this->checkPerformance();
        $this->checkFilePermissions();
        $this->checkHttpClient();
        $this->checkWebServer(true);
    }

    /**
     * Check the config that may slow down the server.
     */
    protected function checkPerformance(): void
    {
        $this->checkPerformancePhpCli();
        $this->checkPerformanceOpcache();
        $this->checkPerformanceApcu();
        $this->checkPerformanceDatabase();
        $this->checkPerformanceWebServer();
        $this->checkPerformanceSolr();
        $this->checkPerformanceRobots();
    }

    protected function checkPerformancePhpCli(): void
    {
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $config = $services->get('Config');

        // Without a configured path, the core runs a shell command to find php
        // before each job.
        $phpcliPath = $config['cli']['phpcli_path'] ?? null;
        if ($phpcliPath) {
            $messenger->addSuccess(new PsrMessage(
                'The path of the PHP-CLI is set in the config, so it is not searched before each job: {path}.', // @translate
                ['path' => $phpcliPath]
            ));
            return;
        }

        $cli = $services->get('Omeka\Cli');
        $start = microtime(true);
        $detected = $cli->getCommandPath('php');
        $duration = (int) round((microtime(true) - $start) * 1000);
        $messenger->addWarning(new PsrMessage(
            'The path of the PHP-CLI is not set in the config, so it is searched with a shell command before each job ({duration} ms here). Set it in the file config/local.config.php: {code}', // @translate
            [
                'duration' => $duration,
                'code' => sprintf("'cli' => ['phpcli_path' => '%s'],", $detected ?: '/usr/bin/php'),
            ]
        ));
    }

    /**
     * Without opcache, each request compiles all the php files of Omeka and of
     * the modules again.
     */
    protected function checkPerformanceOpcache(): void
    {
        $messenger = $this->messenger();
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!$status || empty($status['opcache_enabled'])) {
            $messenger->addError('The php extension "opcache" is not enabled for the web server, so each page compiles all the php files again. Enable it in the config of php (opcache.enable = 1).'); // @translate
            return;
        }

        $memory = $status['memory_usage'] ?? [];
        $stats = $status['opcache_statistics'] ?? [];
        $hitRate = round((float) ($stats['opcache_hit_rate'] ?? 0), 1);
        $free = (int) round(($memory['free_memory'] ?? 0) / 1048576);
        $restarts = (int) ($stats['oom_restarts'] ?? 0) + (int) ($stats['hash_restarts'] ?? 0);
        if (!empty($status['cache_full']) || $restarts) {
            $messenger->addWarning(new PsrMessage(
                'The cache of opcache is full or was restarted {count} times for lack of memory ({free} MB free): increase opcache.memory_consumption and opcache.max_accelerated_files.', // @translate
                ['count' => $restarts, 'free' => $free]
            ));
        } else {
            $messenger->addSuccess(new PsrMessage(
                'The php extension "opcache" is enabled: {rate}% of hits, {free} MB free.', // @translate
                ['rate' => $hitRate, 'free' => $free]
            ));
        }
    }

    /**
     * Omeka caches the metadata of doctrine with apcu, else they are read from
     * the annotations of the entities on each request.
     */
    protected function checkPerformanceApcu(): void
    {
        $messenger = $this->messenger();
        $config = $this->getEvent()->getApplication()->getServiceManager()->get('Config');
        $isDevMode = !empty($config['entity_manager']['is_dev_mode']);

        if (!extension_loaded('apcu') || !ini_get('apc.enabled')) {
            $messenger->addWarning('The php extension "apcu" is not enabled, so the metadata of the database (doctrine) are read again on each request. Install and enable it (package php-apcu) to speed up all the pages.'); // @translate
            return;
        }

        if ($isDevMode) {
            $messenger->addWarning('The php extension "apcu" is enabled, but it is not used by Omeka, because the key ["entity_manager"]["is_dev_mode"] is set in the config. Remove it in production.'); // @translate
            return;
        }

        $info = function_exists('apcu_sma_info') ? @apcu_sma_info(true) : false;
        $free = $info ? (int) round(($info['avail_mem'] ?? 0) / 1048576) : null;
        $messenger->addSuccess(new PsrMessage(
            'The php extension "apcu" is enabled and used to cache the metadata of the database ({free} MB free).', // @translate
            ['free' => $free ?? '?']
        ));
    }

    /**
     * Check the memory of the database and the size of the tables that grow
     * without limit.
     */
    protected function checkPerformanceDatabase(): void
    {
        $messenger = $this->messenger();
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $this->getEvent()->getApplication()->getServiceManager()->get('Omeka\Connection');

        try {
            $variables = $connection->executeQuery("SHOW VARIABLES WHERE Variable_name IN ('innodb_buffer_pool_size', 'innodb_flush_log_at_trx_commit', 'innodb_io_capacity', 'innodb_io_capacity_max', 'innodb_log_file_size', 'innodb_log_files_in_group', 'innodb_redo_log_capacity', 'tmp_table_size', 'max_heap_table_size', 'max_connections', 'query_cache_type', 'query_cache_size', 'slow_query_log', 'version')")->fetchAllKeyValue();
            $status = $connection->executeQuery("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_buffer_pool_reads', 'Innodb_buffer_pool_read_requests', 'Created_tmp_tables', 'Created_tmp_disk_tables', 'Max_used_connections', 'Uptime')")->fetchAllKeyValue();
            $size = (int) $connection->executeQuery('SELECT SUM(`data_length` + `index_length`) FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE()')->fetchOne();
        } catch (\Throwable $e) {
            $messenger->addNotice(new PsrMessage(
                'The config of the database cannot be checked: {message}', // @translate
                ['message' => $e->getMessage()]
            ));
            return;
        }

        $bufferPool = (int) ($variables['innodb_buffer_pool_size'] ?? 0);
        $sizeMb = (int) round($size / 1048576);
        $bufferPoolMb = (int) round($bufferPool / 1048576);
        if ($bufferPool && $bufferPool < $size) {
            $messenger->addWarning(new PsrMessage(
                'The memory of the database (innodb_buffer_pool_size: {buffer} MB) is smaller than the database ({size} MB), so the data are read from the disk: increase it.', // @translate
                ['buffer' => $bufferPoolMb, 'size' => $sizeMb]
            ));
        } else {
            $messenger->addSuccess(new PsrMessage(
                'The memory of the database (innodb_buffer_pool_size: {buffer} MB) contains the whole database ({size} MB).', // @translate
                ['buffer' => $bufferPoolMb, 'size' => $sizeMb]
            ));
        }

        $requests = (int) ($status['Innodb_buffer_pool_read_requests'] ?? 0);
        $reads = (int) ($status['Innodb_buffer_pool_reads'] ?? 0);
        if ($requests > 100000 && $reads / $requests > 0.01) {
            $messenger->addWarning(new PsrMessage(
                '{percent}% of the reads of the database are done on the disk instead of the memory: increase innodb_buffer_pool_size.', // @translate
                ['percent' => round($reads / $requests * 100, 1)]
            ));
        }

        $this->checkPerformanceInnodb($variables, $status, $bufferPool);

        // The sessions are stored in the database by default, and the logs by
        // the module Log.
        $limits = ['session' => 200000, 'log' => 500000];
        $counts = $connection->executeQuery(
            'SELECT `table_name`, `table_rows` FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE() AND `table_name` IN (:tables)',
            ['tables' => array_keys($limits)],
            ['tables' => \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        )->fetchAllKeyValue();
        foreach ($limits as $table => $limit) {
            $count = (int) ($counts[$table] ?? 0);
            if ($count > $limit) {
                $messenger->addWarning(new PsrMessage(
                    'The table "{table}" has about {count} rows, that slow down the requests: clean it with the tasks of the checks and fixes or of the module Log.', // @translate
                    ['table' => $table, 'count' => $count]
                ));
            }
        }

        if (($variables['slow_query_log'] ?? '') === 'ON') {
            $messenger->addNotice('The log of the slow queries of the database is enabled: it may be disabled once the slow queries are fixed.'); // @translate
        }
    }

    /**
     * Check the writes of InnoDB and the counters of the database server.
     *
     * The values that depend on the disk or on the hosting are notices only.
     */
    protected function checkPerformanceInnodb(array $variables, array $status, int $bufferPool): void
    {
        $messenger = $this->messenger();
        $mb = fn ($bytes): int => (int) round((int) $bytes / 1048576);

        if (($variables['innodb_flush_log_at_trx_commit'] ?? '') === '1') {
            $messenger->addNotice('Each commit of the database is written on the disk (innodb_flush_log_at_trx_commit = 1), so each session, hit or save waits for the disk. The value 2 speeds up the writes, but up to one second of transactions may be lost on a crash of the server (not of the database only).'); // @translate
        }

        $ioCapacity = (int) ($variables['innodb_io_capacity'] ?? 0);
        if ($ioCapacity >= 1000) {
            $messenger->addNotice(new PsrMessage(
                'The rate of the writes of the database (innodb_io_capacity: {capacity}, innodb_io_capacity_max: {max}) is set for ssd disks. On mechanical disks, the database saturates them itself: set 200 and 400.', // @translate
                ['capacity' => $ioCapacity, 'max' => (int) ($variables['innodb_io_capacity_max'] ?? 0)]
            ));
        }

        // MySQL 8.0.30 uses a redo log capacity; MariaDB 10.5 a single file.
        $redoLog = (int) ($variables['innodb_redo_log_capacity'] ?? 0)
            ?: (int) ($variables['innodb_log_file_size'] ?? 0) * max(1, (int) ($variables['innodb_log_files_in_group'] ?? 1));
        $redoLogMin = min(1073741824, intdiv($bufferPool, 4));
        if ($redoLog && $redoLog < $redoLogMin) {
            $messenger->addWarning(new PsrMessage(
                'The log of the writes of the database (innodb_log_file_size: {size} MB) is small for its memory ({buffer} MB), so the data are flushed on the disk too often during imports and saves: set it to {recommended} MB.', // @translate
                ['size' => $mb($redoLog), 'buffer' => $mb($bufferPool), 'recommended' => $mb($redoLogMin)]
            ));
        }

        if (($variables['query_cache_type'] ?? 'OFF') !== 'OFF' && (int) ($variables['query_cache_size'] ?? 0)) {
            $messenger->addNotice('The cache of the queries of the database is enabled (query_cache_type), but it is cleared on each write of a table and it is a lock for concurrent requests: disable it (query_cache_type = 0, query_cache_size = 0).'); // @translate
        }

        // The counters below are meaningful only after some time of activity.
        $uptime = (int) ($status['Uptime'] ?? 0);
        if ($uptime < 86400) {
            $messenger->addNotice(new PsrMessage(
                'The database server was started {hours} hours ago, so its counters are not meaningful yet.', // @translate
                ['hours' => intdiv($uptime, 3600)]
            ));
            return;
        }

        $tmpTables = (int) ($status['Created_tmp_tables'] ?? 0);
        $tmpDiskTables = (int) ($status['Created_tmp_disk_tables'] ?? 0);
        if ($tmpTables > 10000 && $tmpDiskTables / $tmpTables > 0.25) {
            $messenger->addWarning(new PsrMessage(
                '{percent}% of the temporary tables of the database are written on the disk: increase tmp_table_size ({tmp} MB) and max_heap_table_size ({heap} MB), the smallest one being used.', // @translate
                [
                    'percent' => round($tmpDiskTables / $tmpTables * 100, 1),
                    'tmp' => $mb($variables['tmp_table_size'] ?? 0),
                    'heap' => $mb($variables['max_heap_table_size'] ?? 0),
                ]
            ));
        }

        $maxConnections = (int) ($variables['max_connections'] ?? 0);
        $maxUsed = (int) ($status['Max_used_connections'] ?? 0);
        if ($maxConnections && $maxUsed >= $maxConnections * 0.9) {
            $messenger->addWarning(new PsrMessage(
                'The database reached {used} connections for a maximum of {max} (max_connections): new requests may be refused. Check the number of processes of the web server and of the background jobs, or increase it.', // @translate
                ['used' => $maxUsed, 'max' => $maxConnections]
            ));
        }
    }

    /**
     * Check the php limits and the delivery of the static files by the web
     * server: process model, compression, cache headers and http/2.
     */
    protected function checkPerformanceWebServer(): void
    {
        $messenger = $this->messenger();

        if (PHP_SAPI === 'apache2handler') {
            $messenger->addNotice('Php runs as a module of Apache (mod_php), so Apache uses the process model "prefork": each process keeps the memory of php, even to serve images and static files. Php-fpm with the model "event" serves more requests with less memory.'); // @translate
        }

        $memoryLimit = (string) ini_get('memory_limit');
        $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];
        $memoryBytes = (int) $memoryLimit * ($units[strtolower(substr(trim($memoryLimit), -1))] ?? 1);
        if ($memoryBytes > 0 && $memoryBytes < 268435456) {
            $messenger->addWarning(new PsrMessage(
                'The memory of php (memory_limit: {limit}) may be too low for the pages and the saves of the resources with many media or values: set at least 256M.', // @translate
                ['limit' => $memoryLimit]
            ));
        }
        $maxExecutionTime = (int) ini_get('max_execution_time');
        if ($maxExecutionTime > 0 && $maxExecutionTime < 60) {
            $messenger->addWarning(new PsrMessage(
                'The duration of a request (max_execution_time: {seconds} s) may be too short to save a resource with many media: set at least 60 s.', // @translate
                ['seconds' => $maxExecutionTime]
            ));
        }

        if (!$this->getRequest() instanceof \Laminas\Http\PhpEnvironment\Request) {
            return;
        }

        $services = $this->getEvent()->getApplication()->getServiceManager();
        $url = $services->get('ViewHelperManager')->get('assetUrl')('css/style.css', 'Omeka', false, false, true);
        try {
            $client = clone $services->get('Omeka\HttpClient');
            $client->resetParameters(true);
            $client->setUri($url)->setOptions(['timeout' => 5]);
            $client->setHeaders(['Accept-Encoding' => 'gzip, deflate, br']);
            $response = $client->send();
        } catch (\Throwable $e) {
            $messenger->addNotice(new PsrMessage(
                'The delivery of the static files could not be checked with a request to {url}: {error}', // @translate
                ['url' => $url, 'error' => $e->getMessage()]
            ));
            return;
        }
        if (!$response->isSuccess()) {
            return;
        }

        $headers = $response->getHeaders();
        if (!$headers->has('Content-Encoding')) {
            $messenger->addWarning(new PsrMessage(
                'The static files are not compressed by the web server ({url}): enable the module "deflate" (or "brotli") of Apache for css, js, json, svg and xml.', // @translate
                ['url' => $url]
            ));
        }
        if (!$headers->has('Cache-Control') && !$headers->has('Expires')) {
            $messenger->addWarning(new PsrMessage(
                'The static files have no cache header ({url}), so the browsers check them again on each page: enable the module "expires" or "headers" of Apache for the assets.', // @translate
                ['url' => $url]
            ));
        }

        // The http client of Omeka uses http/1.1 only, so use curl.
        if (strpos($url, 'https://') === 0 && function_exists('curl_init') && defined('CURL_HTTP_VERSION_2TLS')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_NOBODY => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            ]);
            if (curl_exec($curl) !== false && curl_getinfo($curl, CURLINFO_HTTP_VERSION) !== CURL_HTTP_VERSION_2_0) {
                $messenger->addNotice('The web server does not use http/2, that loads in parallel the many images and files of a page: enable the module "http2" of Apache (with php-fpm and the model "event").'); // @translate
            }
            curl_close($curl);
        }
    }

    /**
     * Check the response time and the memory of the Solr servers used by the
     * search engines of the module Search Solr.
     */
    protected function checkPerformanceSolr(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $module = $services->get('Omeka\ModuleManager')->getModule('SearchSolr');
        if (!$module
            || $module->getState() !== \Omeka\Module\Manager::STATE_ACTIVE
            || !class_exists(\SearchSolr\EngineAdapter\Solarium::class)
        ) {
            return;
        }

        $messenger = $this->messenger();
        $checkedServers = [];
        foreach ($this->api()->search('search_engines')->getContent() as $engine) {
            $adapter = $engine->engineAdapter();
            if (!$adapter instanceof \SearchSolr\EngineAdapter\Solarium || !$adapter->getSolrCore()) {
                continue;
            }
            $settings = $adapter->getSolrCore()->clientSettings();
            if (empty($settings['host']) || empty($settings['core'])) {
                continue;
            }
            $base = sprintf(
                '%s://%s:%s%s/%s/',
                $settings['scheme'] ?: 'http',
                $settings['host'],
                $settings['port'] ?: 8983,
                rtrim((string) $settings['path'], '/'),
                trim((string) ($settings['context'] ?? 'solr'), '/')
            );

            $start = microtime(true);
            $select = $this->solrRequest($base . $settings['core'] . '/select?q=*:*&rows=0&wt=json', $settings);
            $duration = (int) round((microtime(true) - $start) * 1000);
            if ($select === null) {
                $messenger->addError(new PsrMessage(
                    'The Solr core "{core}" of the search engine "{engine}" does not respond.', // @translate
                    ['core' => $settings['core'], 'engine' => $engine->name()]
                ));
                continue;
            }
            $message = new PsrMessage(
                'The Solr core "{core}" responds in {duration} ms ({count} documents).', // @translate
                ['core' => $settings['core'], 'duration' => $duration, 'count' => $select['response']['numFound'] ?? '?']
            );
            $duration > 1000 ? $messenger->addWarning($message) : $messenger->addSuccess($message);

            // The memory is checked once by server.
            if (isset($checkedServers[$base])) {
                continue;
            }
            $checkedServers[$base] = true;
            $system = $this->solrRequest($base . 'admin/info/system?wt=json', $settings);
            $raw = $system['jvm']['memory']['raw'] ?? null;
            if (!$raw || empty($raw['max'])) {
                continue;
            }
            $percent = (int) round(($raw['used'] ?? 0) / $raw['max'] * 100);
            $message = new PsrMessage(
                'The Solr server {server} uses {percent}% of its memory ({used} / {max} MB).', // @translate
                [
                    'server' => $settings['host'] . ':' . ($settings['port'] ?: 8983),
                    'percent' => $percent,
                    'used' => (int) round(($raw['used'] ?? 0) / 1048576),
                    'max' => (int) round($raw['max'] / 1048576),
                ]
            );
            if ($percent > 85) {
                $messenger->addWarning($message);
                $messenger->addWarning('A Solr server without enough memory may stop: increase its memory (SOLR_HEAP) and restart it automatically when it fails (systemd).'); // @translate
            } else {
                $messenger->addSuccess($message);
            }
        }
    }

    /**
     * Get the json response of a Solr url, or null.
     */
    protected function solrRequest(string $url, array $settings): ?array
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        try {
            $client = clone $services->get('Omeka\HttpClient');
            $client->resetParameters(true);
            $client->setUri($url)->setOptions(['timeout' => 5]);
            if (!empty($settings['username'])) {
                $client->setAuth((string) $settings['username'], (string) $settings['password']);
            }
            $response = $client->send();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$response->isSuccess()) {
            return null;
        }
        $json = json_decode($response->getBody(), true);
        return is_array($json) ? $json : null;
    }

    /**
     * The robots may request many pages and exports generated on demand.
     */
    protected function checkPerformanceRobots(): void
    {
        $messenger = $this->messenger();
        $path = OMEKA_PATH . '/robots.txt';
        if (!is_readable($path)) {
            $messenger->addWarning('There is no file "robots.txt" at the root of Omeka, so the robots may request all the pages, including the exports and the searches generated on demand, that may overload the server.'); // @translate
            return;
        }
        $content = (string) file_get_contents($path);
        $count = preg_match_all('~^\s*Disallow\s*:\s*\S~mi', $content);
        $messenger->addSuccess(new PsrMessage(
            'The file "robots.txt" exists, with {count} disallowed paths. Check that it disallows the searches and the exports, that are generated on demand.', // @translate
            ['count' => $count]
        ));
    }

    /**
     * Check that the web server can read the code and write in its directories.
     */
    protected function checkFilePermissions(): void
    {
        $messenger = $this->messenger();
        $config = $this->getEvent()->getApplication()->getServiceManager()->get('Config');
        $filesPath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        $checker = new \EasyAdmin\Stdlib\FilePermissionsChecker();
        $relative = fn ($path) => strpos($path, OMEKA_PATH . '/') === 0 ? substr($path, strlen(OMEKA_PATH) + 1) : $path;

        $unreadable = $checker->unreadable($checker->codeDirectories(OMEKA_PATH));
        foreach ($unreadable as $directory => $paths) {
            $messenger->addError(new PsrMessage(
                '{count} files or directories of "{directory}" are not readable by the server, so some pages may fail: {list}. Check their permissions.', // @translate
                [
                    'count' => count($paths),
                    'directory' => $relative($directory),
                    'list' => implode(', ', array_map($relative, array_slice($paths, 0, 5))) . (count($paths) > 5 ? ', …' : ''),
                ]
            ));
        }

        $unwritable = $checker->unwritable($checker->writableDirectories(OMEKA_PATH, $filesPath));
        if ($unwritable) {
            $messenger->addError(new PsrMessage(
                'Some directories are not writeable by the server, so the uploads, the derivatives or the logs may fail: {list}.', // @translate
                ['list' => implode(', ', array_map($relative, $unwritable))]
            ));
        }

        if (!$unreadable && !$unwritable) {
            $messenger->addSuccess('The files of Omeka, of the modules and of the themes are readable, and the directories of the files are writeable by the server.'); // @translate
        }
    }

    /**
     * Check the indexes that should have been added by the module Common.
     *
     * The indexes of the big tables are added in background on upgrade of the
     * module Common, so they may be missing when the background process failed.
     * When fixed, the missing indexes are added by the job of the module Common,
     * that may be long on a big table.
     */
    protected function checkDatabaseIndexes(bool $fix): ?\Omeka\Entity\Job
    {
        $messenger = $this->messenger();
        if (!class_exists(\Common\Stdlib\DatabaseIndexes::class)
            || !class_exists(\Common\Job\AddDatabaseIndexes::class)
        ) {
            $messenger->addWarning('The module Common should be upgraded to check the database indexes.'); // @translate
            return null;
        }

        $services = $this->getEvent()->getApplication()->getServiceManager();
        $missingIndexes = \Common\Stdlib\DatabaseIndexes::missing($services->get('Omeka\Connection'));
        if (!$missingIndexes) {
            $messenger->addSuccess('All the database indexes added by the module Common exist.'); // @translate
            return null;
        }

        $list = implode(', ', array_map(fn ($entry) => $entry['table'] . '/' . $entry['index'], $missingIndexes));
        if (!$fix) {
            $messenger->addWarning(new PsrMessage(
                'Some database indexes that should have been added by the module Common are missing: {list}. Run the task to add them.', // @translate
                ['list' => $list]
            ));
            return null;
        }

        /** @var \Omeka\Job\Dispatcher $dispatcher */
        $dispatcher = $services->get(\Omeka\Job\Dispatcher::class);
        $job = $dispatcher->dispatch(\Common\Job\AddDatabaseIndexes::class);
        $messenger->addNotice(new PsrMessage(
            'Some database indexes that should have been added by the module Common are missing: {list}. They are being added in background (job #{job_id}).', // @translate
            ['list' => $list, 'job_id' => $job->getId()]
        ));
        return $job;
    }

    /**
     * Check the configuration of the web server for the files: compatibility
     * of the root ".htaccess" with the active modules and protection of the
     * sensitive directories, that depends on the server.
     *
     * @param bool $probe Check that the ".htaccess" are applied with a request
     *   to a protected directory of this server.
     */
    protected function checkWebServer(bool $probe): void
    {
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $moduleManager = $services->get('Omeka\ModuleManager');

        $activeModules = [];
        foreach (array_keys(\EasyAdmin\Stdlib\HtaccessAudit::MODULE_ROUTES) as $moduleName) {
            $module = $moduleManager->getModule($moduleName);
            if ($module && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE) {
                $activeModules[] = $moduleName;
            }
        }

        $htaccessPath = OMEKA_PATH . '/.htaccess';
        $htaccess = is_readable($htaccessPath) ? (string) file_get_contents($htaccessPath) : null;
        $serverSoftware = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');

        $issues = (new \EasyAdmin\Stdlib\HtaccessAudit())->audit($htaccess, $activeModules, $serverSoftware);
        foreach ($issues as [$level, $template, $params]) {
            $message = new PsrMessage($template, $params);
            if ($level === 'error') {
                $messenger->addError($message);
            } elseif ($level === 'warning') {
                $messenger->addWarning($message);
            } else {
                $messenger->addNotice($message);
            }
        }
        if (!$issues) {
            $messenger->addSuccess(new PsrMessage(
                'Web server ({server}): the file ".htaccess" is compatible with the active modules.', // @translate
                ['server' => $serverSoftware ?: $this->translate('unknown')] // @translate
            ));
        }

        if ($probe) {
            $this->probeHtaccessProtection();
        }
    }

    /**
     * Request a protected file of "files/" to check that the ".htaccess" are
     * applied by the web server.
     */
    protected function probeHtaccessProtection(): void
    {
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $config = $services->get('Config');
        $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        // The files must be served from the directory of Omeka to be probed.
        if (realpath($basePath) !== realpath(OMEKA_PATH . '/files')
            || !$this->getRequest() instanceof \Laminas\Http\PhpEnvironment\Request
        ) {
            return;
        }

        $protected = null;
        foreach (glob($basePath . '/*/.htaccess') ?: [] as $file) {
            if (stripos((string) file_get_contents($file), 'deny') !== false) {
                $protected = basename(dirname($file));
                break;
            }
        }
        if (!$protected) {
            return;
        }

        $helpers = $services->get('ViewHelperManager');
        $url = $helpers->get('serverUrl')($helpers->get('basePath')('/files/' . $protected . '/.htaccess'));
        try {
            $client = clone $services->get('Omeka\HttpClient');
            $client->resetParameters(true);
            $client->setUri($url)->setOptions(['timeout' => 5]);
            $status = $client->send()->getStatusCode();
        } catch (\Throwable $e) {
            $messenger->addNotice(new PsrMessage(
                'The protection of the directories could not be checked with a request to {url}: {error}', // @translate
                ['url' => $url, 'error' => $e->getMessage()]
            ));
            return;
        }

        if ($status === 200) {
            $messenger->addError(new PsrMessage(
                'The protected file {url} is public: the files ".htaccess" are not applied by the web server (option "AllowOverride" of Apache, or another server), so the sensitive directories of "files/" are public. Protect them in the config of the server.', // @translate
                ['url' => $url]
            ));
        } else {
            $messenger->addSuccess(new PsrMessage(
                'The files ".htaccess" are applied: the protected file {url} is not public (http status {status}).', // @translate
                ['url' => $url, 'status' => $status]
            ));
        }
    }

    /**
     * Check the http client: adapter, proxy, certificates and access to the
     * web, that may change after a copy on another server.
     */
    protected function checkHttpClient(): void
    {
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $info = $this->httpClientInfo();

        $messenger->addNotice(new PsrMessage(
            'The http client uses the adapter "{adapter}" and {proxy}.', // @translate
            [
                'adapter' => $info['adapter'],
                'proxy' => $info['proxy']
                    ? (string) new PsrMessage('the proxy "{proxy}" (set in {source})', ['proxy' => $info['proxy'], 'source' => $info['source']]) // @translate
                    : $this->translate('no proxy'), // @translate
            ]
        ));

        if ($info['ignoredEnv']) {
            $messenger->addWarning(new PsrMessage(
                'The environment defines a proxy ({vars}), but the adapter "{adapter}" ignores it: set the keys "proxy_host" and "proxy_port" of "http_client" in the file "config/local.config.php", or use the adapter "curl".', // @translate
                ['vars' => implode(', ', array_keys($info['env'])), 'adapter' => $info['adapter']]
            ));
        }

        foreach ($info['sslMissing'] as $key => $path) {
            $messenger->addError(new PsrMessage(
                'The path set in the key "{key}" of "http_client" does not exist on this server: {path}. The secure requests will fail.', // @translate
                ['key' => $key, 'path' => $path]
            ));
        }

        $url = 'https://omeka.org/';
        try {
            $client = clone $services->get('Omeka\HttpClient');
            $client->resetParameters(true);
            $client->setUri($url)->setMethod('HEAD')->setOptions(['timeout' => 10]);
            $response = $client->send();
            $messenger->addSuccess(new PsrMessage(
                'The server can access the web ({url}: http status {status}).', // @translate
                ['url' => $url, 'status' => $response->getStatusCode()]
            ));
        } catch (\Throwable $e) {
            $messenger->addError(new PsrMessage(
                'The server cannot access the web ({url}): {error}. Check the proxy and the firewall: the catalogue of modules, the updates, the imports and the value suggestions will fail.', // @translate
                ['url' => $url, 'error' => $e->getMessage()]
            ));
        }
    }

    /**
     * Check who may receive the emails of this install.
     *
     * A copy of the database contains the real accounts and the real recipients
     * of the notifications, so the emails of the tests may reach them, unless
     * the option to protect a test copy is set.
     */
    protected function checkMailRecipients(): void
    {
        $messenger = $this->messenger();
        $audit = $this->mailAudit();

        $modes = [
            '' => 'none', // @translate
            'redirect' => 'redirection to {email}', // @translate
            'team' => 'only to the domains of the team', // @translate
            'capture' => 'capture in files, nothing sent', // @translate
        ];
        $messenger->addNotice(new PsrMessage(
            'Emails: transport "{transport}"{sent}, protection of a test copy: {protection}. Domains of the team: {domains}.', // @translate
            [
                'transport' => $audit['transport'],
                'sent' => $audit['real'] ? '' : sprintf(' (%s)', $this->translate('nothing is sent')), // @translate
                'protection' => (string) new PsrMessage($modes[$audit['mode']] ?? $modes[''], ['email' => $audit['redirectTo'] ?: $this->translate('capture')]), // @translate
                'domains' => $audit['domains'] ? implode(', ', $audit['domains']) : $this->translate('none'), // @translate
            ]
        ));

        $messenger->addNotice(new PsrMessage(
            'Accounts: {total} ({active} active, {admins} administrators), including {outside} active accounts outside the domains of the team.', // @translate
            $audit['users']
        ));

        if ($audit['recipients']) {
            $messenger->addNotice(new PsrMessage(
                'Recipients set in the settings outside the domains of the team: {list}.', // @translate
                ['list' => implode(', ', array_slice($audit['recipients'], 0, 20)) . (count($audit['recipients']) > 20 ? ' …' : '')]
            ));
        }

        if ($audit['real']
            && $audit['mode'] === ''
            && ($audit['users']['outside'] || $audit['recipients'])
        ) {
            $messenger->addWarning(new PsrMessage(
                'This install can send emails to {users} real users and {recipients} recipients set in the settings. On a test copy, set the option "Emails of a test copy" in the settings, or run the task of the environment settings in mode test.', // @translate
                ['users' => $audit['users']['outside'], 'recipients' => count($audit['recipients'])]
            ));
        }
    }

    /**
     * Get the transport, the protection and the recipients of the emails.
     *
     * @return array Keys: transport, real, mode, redirectTo, domains, users,
     *   recipients.
     */
    protected function mailAudit(): array
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $connection = $services->get('Omeka\Connection');
        $settings = $services->get('Omeka\Settings');
        $config = $services->get('Config');

        $transport = strtolower((string) ($config['mail']['transport']['type'] ?? 'sendmail'));
        $domains = \EasyAdmin\Service\Mail\MailerTestCopyDelegatorFactory::teamDomains($settings);
        $isTeam = function (string $email) use ($domains): bool {
            return in_array(strtolower(substr((string) strrchr($email, '@'), 1)), $domains, true);
        };

        $users = ['total' => 0, 'active' => 0, 'admins' => 0, 'outside' => 0];
        foreach ($connection->executeQuery('SELECT email, role, is_active FROM user')->fetchAllAssociative() as $user) {
            ++$users['total'];
            if ($user['is_active']) {
                ++$users['active'];
                if (!$isTeam($user['email'])) {
                    ++$users['outside'];
                }
            }
            if (in_array($user['role'], ['global_admin', 'site_admin'], true)) {
                ++$users['admins'];
            }
        }

        // The settings of the module are excluded: they are the protection.
        $recipients = [];
        $values = $connection->executeQuery(
            "SELECT value FROM setting WHERE id NOT LIKE 'easyadmin\\_mail\\_%' UNION ALL SELECT value FROM site_setting"
        )->fetchFirstColumn();
        foreach ($values as $value) {
            preg_match_all('~[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}~i', (string) $value, $matches);
            foreach ($matches[0] as $email) {
                $email = strtolower($email);
                if (!$isTeam($email)) {
                    $recipients[$email] = $email;
                }
            }
        }
        sort($recipients);

        return [
            'transport' => $transport,
            'real' => !in_array($transport, ['file', 'inmemory'], true),
            'mode' => (string) $settings->get('easyadmin_mail_test_copy', ''),
            'redirectTo' => (string) $settings->get('easyadmin_mail_redirect_to', ''),
            'domains' => $domains,
            'users' => $users,
            'recipients' => array_values($recipients),
        ];
    }

    /**
     * Get the configuration of the http client that depends on the server.
     *
     * The proxy may be set in the config ("proxy_host", used by the adapters
     * proxy and curl), in the options of curl, or in the environment, that is
     * used by curl only. The credentials are redacted.
     *
     * @return array Keys: adapter, proxy, source, env, ignoredEnv, sslMissing.
     */
    protected function httpClientInfo(): array
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $config = $services->get('Config')['http_client'] ?? [];

        $adapter = $config['adapter'] ?? null;
        if (is_string($adapter)) {
            $adapter = ['curl' => \Laminas\Http\Client\Adapter\Curl::class, 'socket' => \Laminas\Http\Client\Adapter\Socket::class][strtolower($adapter)] ?? $adapter;
        }
        if (!$adapter) {
            $adapter = extension_loaded('curl') ? \Laminas\Http\Client\Adapter\Curl::class : \Laminas\Http\Client\Adapter\Socket::class;
        }
        $isCurl = is_string($adapter) && is_a($adapter, \Laminas\Http\Client\Adapter\Curl::class, true);

        $redact = fn (string $url): string => preg_replace('~^([a-z0-9+.-]*://)?[^/@]+@~i', '$1***@', $url);

        $env = [];
        foreach (['https_proxy', 'HTTPS_PROXY', 'http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                $env[$name] = $redact($value);
            }
        }

        $proxy = null;
        $source = null;
        if (!empty($config['proxy_host'])) {
            $proxy = $config['proxy_host'] . (empty($config['proxy_port']) ? '' : ':' . $config['proxy_port']);
            if (!empty($config['proxy_user'])) {
                $proxy = '***@' . $proxy;
            }
            $source = '"config/local.config.php"';
        } elseif (defined('CURLOPT_PROXY') && !empty($config['curloptions'][CURLOPT_PROXY])) {
            $proxy = $redact((string) $config['curloptions'][CURLOPT_PROXY]);
            $source = $this->translate('the options of curl in "config/local.config.php"'); // @translate
        } elseif ($env && $isCurl) {
            $proxy = reset($env);
            $source = $this->translate('the environment of the server'); // @translate
        }

        $sslMissing = [];
        foreach (['sslcafile', 'sslcapath'] as $key) {
            if (!empty($config[$key]) && !file_exists($config[$key])) {
                $sslMissing[$key] = $config[$key];
            }
        }

        return [
            'adapter' => is_string($adapter) ? substr(strrchr('\\' . $adapter, '\\'), 1) : get_class($adapter),
            'proxy' => $proxy,
            'source' => $source,
            'env' => $env,
            'ignoredEnv' => $env && !$isCurl && !$proxy,
            'sslMissing' => $sslMissing,
        ];
    }

    /**
     * List the database tables that neither the core nor an active module
     * declares. They are split in three groups: tables of an installed but
     * inactive module (kept, used again once the module is reactivated), tables
     * likely useless (module present on disk but not installed, or a removed
     * feature: temporary or test tables, old triplestore, reference_metadata,
     * the term table replaced by concept…), and other unexplained tables. The
     * task only lists them and never drops anything.
     *
     * A table is legitimate when it is declared by the core schema, mapped by
     * an active entity, or declared by an active module (entity,
     * "data/install/schema.sql" or a "CREATE TABLE" in its "Module.php"). Some
     * tables are created by a third party library of a module (e.g. the
     * triplestore of the module Sparql through semsol/arc2): they are matched
     * by a curated name pattern so they follow the state of their module. An
     * inactive module is still installed, unlike a module present on disk but
     * absent from the "module" table.
     */
    protected function checkOrphanTables(): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $services->get('Omeka\Connection');
        /** @var \Doctrine\ORM\EntityManager $entityManager */
        $entityManager = $services->get('Omeka\EntityManager');

        // Core tables (including the non-entity ones: migration, session…).
        $legit = $this->orphanParseCreateTables(OMEKA_PATH . '/application/data/install/schema.sql');
        $legit['migration'] = true;

        // Tables mapped by the active entities (core and active modules),
        // including the many-to-many join tables of their associations.
        try {
            foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $meta) {
                if ($meta->isMappedSuperclass) {
                    continue;
                }
                $table = $meta->getTableName();
                if ($table) {
                    $legit[strtolower($table)] = true;
                }
                foreach ($meta->associationMappings as $mapping) {
                    if (!empty($mapping['joinTable']['name'])) {
                        $legit[strtolower($mapping['joinTable']['name'])] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            $messenger->addError(new PsrMessage(
                'The mapping of the entities could not be read ({message}); the list of useless tables cannot be built.', // @translate
                ['message' => $e->getMessage()]
            ));
            return;
        }

        $tables = $connection->executeQuery('SHOW TABLES')->fetchFirstColumn();

        // Approximate row counts for the whole schema in a single query.
        $counts = [];
        foreach ($connection->executeQuery(
            'SELECT table_name AS n, table_rows AS r FROM information_schema.tables WHERE table_schema = DATABASE()'
        )->fetchAllAssociative() as $row) {
            $counts[strtolower((string) $row['n'])] = (int) $row['r'];
        }

        // Modules present in the "module" table are installed (active or not);
        // the state is matched case-insensitively with the directory name.
        $states = [];
        foreach ($connection->executeQuery('SELECT id, is_active FROM module')->fetchAllAssociative() as $row) {
            $states[strtolower($row['id'])] = (bool) $row['is_active'];
        }

        // Tables created by a third party library of a module, by name pattern.
        $libraryPatterns = [
            // Triplestore of the module Sparql, created by semsol/arc2.
            'sparql' => '/^triplestore_/i',
        ];

        // Owner of a table declared by a non-active module: name and whether it
        // is still installed (inactive) or only present on disk (not
        // installed).
        $owner = [];
        foreach ([OMEKA_PATH . '/modules', OMEKA_PATH . '/composer-addons/modules'] as $modulesPath) {
            foreach (glob($modulesPath . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                if (!is_file($dir . '/Module.php')) {
                    continue;
                }
                $key = strtolower($name);
                $active = $states[$key] ?? false;
                $installed = array_key_exists($key, $states);
                $declared = $this->orphanScanModuleTables($dir);
                if (isset($libraryPatterns[$key])) {
                    foreach ($tables as $table) {
                        if (preg_match($libraryPatterns[$key], $table)) {
                            $declared[strtolower($table)] = true;
                        }
                    }
                }
                foreach ($declared as $table => $_) {
                    if ($active) {
                        $legit[$table] = true;
                    } elseif (!isset($owner[$table])) {
                        $owner[$table] = ['module' => $name, 'installed' => $installed];
                    }
                }
            }
        }

        // A candidate is very likely useless when its name is a temporary or
        // test table, or matches a removed or replaced feature.
        $removedPattern = '/^(_|reference_metadata$|terms?$|triplestore)/i';

        $inactive = [];
        $useless = [];
        $review = [];
        foreach ($tables as $table) {
            $key = strtolower($table);
            if (isset($legit[$key])) {
                continue;
            }
            $rows = $counts[$key] ?? 0;
            if (isset($owner[$key])) {
                if ($owner[$key]['installed']) {
                    $inactive[] = sprintf('%s (~%d rows) — module %s', $table, $rows, $owner[$key]['module']);
                } else {
                    $useless[] = sprintf('%s (~%d rows) — module %s (present but not installed)', $table, $rows, $owner[$key]['module']);
                }
            } elseif (preg_match($removedPattern, $table)) {
                $useless[] = sprintf('%s (~%d rows) — removed feature', $table, $rows);
            } else {
                $review[] = sprintf('%s (~%d rows)', $table, $rows);
            }
        }

        if (!$inactive && !$useless && !$review) {
            $messenger->addSuccess('No useless table found: every table is declared by the core or an installed module.'); // @translate
            return;
        }

        if ($inactive) {
            sort($inactive);
            $message = new PsrMessage(
                "Tables of installed but inactive modules (kept, they are used again once the module is reactivated):\n{list}", // @translate
                ['list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $inactive))]
            );
            $message->setEscapeHtml(false);
            $messenger->addNotice($message);
        }
        if ($useless) {
            sort($useless);
            $message = new PsrMessage(
                "Tables likely useless (module uninstalled or removed feature):\n{list}", // @translate
                ['list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $useless))]
            );
            $message->setEscapeHtml(false);
            $messenger->addWarning($message);
        }
        if ($review) {
            sort($review);
            $message = new PsrMessage(
                "Tables declared by no installed module (review before dropping; they may hold data):\n{list}", // @translate
                ['list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $review))]
            );
            $message->setEscapeHtml(false);
            $messenger->addWarning($message);
        }
        $messenger->addNotice('This task never drops any table: verify each one before removing it.'); // @translate
    }

    /**
     * Table names declared by a module: entities (src/Entity), install schema
     * ("data/install/schema.sql") and "CREATE TABLE" statements of Module.php.
     *
     * @return array<string, true>
     */
    protected function orphanScanModuleTables(string $dir): array
    {
        return $this->orphanParseEntityTables($dir . '/src/Entity')
            + $this->orphanParseCreateTables($dir . '/data/install/schema.sql')
            + $this->orphanParseCreateTables($dir . '/Module.php');
    }

    /**
     * Table names of the "CREATE TABLE" statements of a sql or php file.
     *
     * @return array<string, true>
     */
    protected function orphanParseCreateTables(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $tables = [];
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"\']?([a-z0-9_]+)[`"\']?/i', (string) file_get_contents($file), $matches)) {
            foreach ($matches[1] as $table) {
                $tables[strtolower($table)] = true;
            }
        }
        return $tables;
    }

    /**
     * Table names of the Doctrine entities of a directory: the explicit table
     * name of the mapping, else the underscored class name (the naming strategy
     * of Omeka), so inactive modules (not in the metadata) are covered.
     *
     * @return array<string, true>
     */
    protected function orphanParseEntityTables(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $tables = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $content = (string) file_get_contents($file);
            if (preg_match('/(?:#\[\s*ORM\\\\Table\s*\(\s*name\s*:\s*|@(?:ORM\\\\)?Table\s*\(\s*name\s*=\s*)[\'"]([a-z0-9_]+)[\'"]/i', $content, $m)) {
                $tables[strtolower($m[1])] = true;
            } elseif (preg_match('/\bclass\s+([A-Za-z0-9_]+)/', $content, $m)) {
                $tables[strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $m[1]))] = true;
            }
        }
        return $tables;
    }

    /**
     * List (and optionally adapt) the settings that depend on the server, so
     * they can be reviewed after a copy of the database (prod to test/dev).
     *
     * Only settings whose values are environment-specific are reported: the
     * installation title, urls, hosts, paths, emails, api keys and tokens. The
     * detection is based on the name of the setting, so it covers modules
     * without any dependency on them. Secret values (keys, tokens, passwords)
     * are redacted. The mode "test" or "production" adapts the few settings that
     * distinguish a test copy; all other values require a new server-specific
     * value and are listed for a manual review.
     *
     * Empty settings are listed only when $includeEmpty is set, and some known
     * settings that match a pattern but never depend on the server (standard
     * rights uris, durations, static route paths…) are always excluded.
     */
    protected function checkSettingsEnvironment(string $mode, bool $includeEmpty): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();

        $services = $this->getEvent()->getApplication()->getServiceManager();
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $services->get('Omeka\Connection');

        // Settings matching a pattern but never depending on the server: they
        // are standard rights uris, durations wrongly matched as "token", or
        // static route paths. They are always excluded from the report.
        $excluded = [
            'iiifserver_manifest_rights_uri',
            'iiifserver_manifest_rights_url',
            'imageserver_info_rights_uri',
            'imageserver_info_rights_url',
            'botchallenge_exception_paths',
            'oaipmhrepository_token_expiration_time',
            'aigenerator_max_tokens',
            'contribute_token_duration',
            'guest_forgot_password_html_after',
            'guest_forgot_password_html_before',
            'guest_forgot_password_use_link_in_dialog_login',
        ];

        // Category of a setting, or null when it is not environment-specific.
        // Order matters: secrets are checked before emails/urls/paths so a key
        // like "credential_key_path" is redacted instead of shown as a path.
        $categorize = function (string $key) use ($excluded): ?string {
            if (in_array($key, $excluded, true)) {
                return null;
            }
            if ($key === 'installation_title' || $key === 'easyadmin_admin_color') {
                return 'title';
            }
            // Scripts of statistics: a copy sends its visits to the analytics
            // server of the original site.
            if (preg_match('/^analyticssnippet_inline_/', $key)) {
                return 'tracking';
            }
            if (preg_match('/(api_?key|_token|_secret|password|_credential)/', $key)) {
                return 'secret';
            }
            if (preg_match('/(_email|_recipient|_sender|reply_to)/', $key)) {
                return 'email';
            }
            if (preg_match('/(base_uri|_uri|_url|apiurl|_host|_hostname|_endpoint)/', $key)) {
                return 'url';
            }
            if ($key === 'oaipmhrepository_namespace_id') {
                return 'host';
            }
            if (preg_match('/(_path|_dir|_directory)/', $key)) {
                return 'path';
            }
            return null;
        };

        $labels = [
            'title' => 'Installation title and color of the admin interface', // @translate
            'tracking' => 'Statistics trackers (scripts sending the visits to an analytics server)', // @translate
            'url' => 'Urls, hosts and endpoints', // @translate
            'host' => 'Host names used as identifiers', // @translate
            'path' => 'Paths and directories', // @translate
            'email' => 'Emails', // @translate
            'secret' => 'Api keys, tokens and secrets (redacted)', // @translate
        ];

        $isEmpty = fn ($value): bool => $value === null || $value === '' || $value === [];

        // The category is guessed from the name, so filter out false positives
        // (option tokens, flags, email templates…) by the shape of the value.
        // The installation title is always shown; empty values only when the
        // option is set, as they may need a server-specific value.
        $relevant = function (string $category, $value) use ($isEmpty, $includeEmpty): bool {
            if ($category === 'title') {
                return true;
            }
            if ($isEmpty($value)) {
                return $includeEmpty;
            }
            if ($category === 'secret') {
                return true;
            }
            $flat = is_array($value)
                ? implode(' ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value))
                : (is_scalar($value) ? (string) $value : '');
            switch ($category) {
                case 'url': return str_contains($flat, '://') || str_starts_with($flat, '//');
                case 'host': return str_contains($flat, '.');
                case 'path': return str_contains($flat, '/');
                case 'email': return str_contains($flat, '@');
                default: return true;
            }
        };

        // Format a decoded value for display, redacting secrets.
        $format = function ($value, bool $secret) use ($isEmpty): string {
            if ($isEmpty($value)) {
                return '(empty)';
            }
            if ($secret) {
                return '••• (defined)';
            }
            if (is_scalar($value)) {
                return (string) $value;
            }
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        };

        $grouped = array_fill_keys(array_keys($labels), []);

        // The urls pointing to another server than the current one are the
        // most likely to be wrong after a copy of the database.
        $currentHost = strtolower((string) parse_url($this->viewHelpers()->get('ServerUrl')->__invoke(), PHP_URL_HOST));
        $otherHosts = [];

        $collect = function (string $key, $rawValue, string $prefix) use ($categorize, $relevant, $format, $currentHost, &$grouped, &$otherHosts): void {
            $category = $categorize($key);
            if (!$category) {
                return;
            }
            $value = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
            if (!$relevant($category, $value)) {
                return;
            }
            $line = sprintf('%s%s = %s', $prefix, $key, $format($value, $category === 'secret'));
            $grouped[$category][] = $line;
            if ($category === 'url' && $currentHost !== '') {
                $flat = is_array($value) ? (string) json_encode($value, JSON_UNESCAPED_SLASHES) : (string) $value;
                preg_match_all('~(?:https?:)?//([a-z0-9.-]+)~i', $flat, $matches);
                foreach (array_unique(array_map('strtolower', $matches[1])) as $host) {
                    if ($host !== $currentHost) {
                        $otherHosts[] = $line;
                        break;
                    }
                }
            }
        };

        $settings = $connection->executeQuery('SELECT id, value FROM setting ORDER BY id')->fetchAllAssociative();
        foreach ($settings as $row) {
            $collect($row['id'], $row['value'], '');
        }

        $siteSettings = $connection->executeQuery('SELECT id, site_id, value FROM site_setting ORDER BY site_id, id')->fetchAllAssociative();
        foreach ($siteSettings as $row) {
            $collect($row['id'], $row['value'], sprintf('[site #%s] ', $row['site_id']));
        }

        $blocks = [];
        foreach ($labels as $category => $label) {
            if (!$grouped[$category]) {
                continue;
            }
            $blocks[] = '<strong>' . $this->translator()->translate($label) . '</strong><br/>'
                . implode('<br/>', array_map('htmlspecialchars', $grouped[$category]));
        }

        if (!$blocks) {
            $messenger->addNotice('No environment-specific setting found.'); // @translate
        } else {
            $message = new PsrMessage(
                "Settings to review after a copy of the database:\n{list}", // @translate
                ['list' => '<br/><br/>' . implode('<br/><br/>', $blocks)]
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        }

        if ($otherHosts) {
            $message = new PsrMessage(
                "Settings with an url of another server than this one ({host}), to check first:\n{list}", // @translate
                ['host' => $currentHost, 'list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $otherHosts))]
            );
            $message->setEscapeHtml(false);
            $messenger->addWarning($message);
        }

        $this->checkSettingsImageServer();

        // The proxy and the certificates of the http client are set in the file
        // config or in the environment, so they may be the ones of the server
        // of the copy.
        $info = $this->httpClientInfo();
        $lines = [sprintf('adapter = %s', $info['adapter'])];
        $lines[] = $info['proxy']
            ? sprintf('proxy = %s (%s)', $info['proxy'], $info['source'])
            : 'proxy = ' . $this->translate('none'); // @translate
        foreach ($info['env'] as $name => $value) {
            $lines[] = sprintf('$%s = %s', $name, $value);
        }
        foreach ($info['sslMissing'] as $key => $path) {
            $lines[] = sprintf('%s = %s (%s)', $key, $path, $this->translate('missing')); // @translate
        }
        $message = new PsrMessage(
            "Http client and proxy (file config/local.config.php and environment), to check after a copy on another server:\n{list}", // @translate
            ['list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $lines))]
        );
        $message->setEscapeHtml(false);
        if ($info['sslMissing'] || $info['ignoredEnv']) {
            $messenger->addWarning($message);
        } else {
            $messenger->addNotice($message);
        }

        $this->checkMailRecipients();

        // Configuration outside the settings tables, not detectable here.
        $messenger->addNotice(new PsrMessage(
            'Also review configurations stored outside the settings: search engines (SearchSolr cores/nodes, url and host), file paths and mailer in "config/local.config.php", and any external service of the modules.' // @translate
        ));

        if ($mode === 'test') {
            $this->snapshotSettingsForProduction();
            $this->adaptSettingsForTest();
        } elseif ($mode === 'preprod') {
            $this->snapshotSettingsForProduction();
            $this->adaptSettingsForPreprod();
        } elseif ($mode === 'production') {
            $this->adaptSettingsForProduction();
        }
    }

    /**
     * Save the settings of the production before they are adapted.
     *
     * Without it, the adaptation is a one way process: the statistics
     * trackers, the external services and the settings that identify the
     * server are emptied or rewritten, and the production cannot be restored.
     * The snapshot is kept in the settings, so it follows a copy of the
     * database.
     */
    protected function snapshotSettingsForProduction(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $siteSettings = $services->get('Omeka\Settings\Site');
        $connection = $services->get('Omeka\Connection');

        // A second adaptation must not save the values of the first one. The
        // save follows a copy of the database, so it may describe a server
        // that is not the production any more: the server and the date are
        // displayed, so the administrator can check them.
        $existing = $settings->get(self::SETTING_SNAPSHOT);
        if ($existing) {
            $this->messenger()->addNotice(new PsrMessage(
                'The settings of the server "{host}", saved on {date}, are kept, so this production can still be restored. Use the mode "production" to restore and remove them when they are not the ones of the production any more.', // @translate
                [
                    'host' => ($existing['host'] ?? '') ?: '[?]',
                    'date' => ($existing['created'] ?? '') ?: '[?]',
                ]
            ));
            return;
        }

        // The settings still identify the original server at this point.
        $snapshot = [
            'host' => $this->originalHost()
                ?: strtolower((string) parse_url((string) $this->viewHelpers()->get('ServerUrl')->__invoke(), PHP_URL_HOST)),
            'created' => (new \DateTime('now'))->format('Y-m-d H:i:s'),
            'settings' => [],
            'site_settings' => [],
        ];
        foreach (self::SNAPSHOT_SETTINGS as $key) {
            $snapshot['settings'][$key] = $settings->get($key);
        }
        foreach ($connection->fetchFirstColumn('SELECT id FROM site ORDER BY id') as $siteId) {
            $siteSettings->setTargetId((int) $siteId);
            foreach (self::SNAPSHOT_SITE_SETTINGS as $key) {
                $snapshot['site_settings'][(int) $siteId][$key] = $siteSettings->get($key);
            }
        }

        $settings->set(self::SETTING_SNAPSHOT, $snapshot);
        $this->messenger()->addSuccess(new PsrMessage(
            'The settings of the server "{host}" were saved ({count} settings): they will be restored with the mode "production".', // @translate
            ['host' => $snapshot['host'] ?: '[?]', 'count' => count($snapshot['settings'])]
        ));
    }

    /**
     * Restore the settings saved before the adaptation.
     *
     * @return bool False when there is no snapshot, for a copy adapted before
     * this feature or adapted by hand.
     */
    protected function restoreSettingsFromSnapshot(): bool
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $siteSettings = $services->get('Omeka\Settings\Site');

        $snapshot = $settings->get(self::SETTING_SNAPSHOT);
        if (!$snapshot || !is_array($snapshot)) {
            return false;
        }

        foreach ($snapshot['settings'] ?? [] as $key => $value) {
            $settings->set($key, $value);
        }
        foreach ($snapshot['site_settings'] ?? [] as $siteId => $values) {
            $siteSettings->setTargetId((int) $siteId);
            foreach ($values as $key => $value) {
                $siteSettings->set($key, $value);
            }
        }
        $settings->delete(self::SETTING_SNAPSHOT);

        $this->messenger()->addSuccess(new PsrMessage(
            'The settings of the server "{host}", saved on {date}, were restored, the statistics trackers and the external services included.', // @translate
            [
                'host' => ($snapshot['host'] ?? '') ?: '[?]',
                'date' => ($snapshot['created'] ?? '') ?: '[?]',
            ]
        ));
        return true;
    }

    /**
     * Get the host of the original server, still present in the settings.
     */
    protected function originalHost(): ?string
    {
        $settings = $this->getEvent()->getApplication()->getServiceManager()->get('Omeka\Settings');
        $currentHost = strtolower((string) parse_url((string) $this->viewHelpers()->get('ServerUrl')->__invoke(), PHP_URL_HOST));
        foreach (['imageserver_base_url', 'oaipmhrepository_namespace_id'] as $key) {
            $value = (string) $settings->get($key, '');
            $host = strtolower((string) (str_contains($value, '//') ? parse_url($value, PHP_URL_HOST) : $value));
            if ($host !== '' && $host !== $currentHost) {
                return $host;
            }
        }
        return null;
    }

    /**
     * Adapt the settings for a preprod copy of a site.
     *
     * Unlike a test copy, a preprod is a real instance, that may become the
     * production: the files are served by the production instead of being
     * replaced by fake images, and the errors are displayed to the admins
     * only. Like a test copy, it must never send the emails of the users nor
     * the statistics of the production.
     */
    protected function adaptSettingsForPreprod(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $messenger = $this->messenger();

        $originalHost = $this->originalHost();

        $title = (string) $settings->get('installation_title', '');
        if (mb_strpos($title, 'PREPROD') === 0) {
            $messenger->addNotice(new PsrMessage(
                'The installation title already starts with « PREPROD »: {title}', // @translate
                ['title' => $title]
            ));
        } else {
            $newTitle = trim('PREPROD ' . $title);
            $settings->set('installation_title', $newTitle);
            $messenger->addSuccess(new PsrMessage(
                'The installation title is now: {title}', // @translate
                ['title' => $newTitle]
            ));
        }

        // A color already chosen is kept.
        if (!$settings->get('easyadmin_admin_color')) {
            $settings->set('easyadmin_admin_color', self::PREPROD_BOARD_COLOR);
            $messenger->addSuccess(new PsrMessage(
                'The admin interface is now colored ({color}).', // @translate
                ['color' => self::PREPROD_BOARD_COLOR]
            ));
        }

        // A preprod is used by real users, so the errors stay for the admins.
        if ($settings->get('easyadmin_display_exception') !== 'admin') {
            $settings->set('easyadmin_display_exception', 'admin');
            $messenger->addSuccess(new PsrMessage(
                'The errors are now displayed on screen for the admins only.' // @translate
            ));
        }

        // The real users must never receive the emails of a preprod, so the
        // redirection is forced, even when another mode was set.
        $user = $services->get('Omeka\AuthenticationService')->getIdentity();
        $email = (string) ($settings->get('easyadmin_mail_redirect_to') ?: ($user ? $user->getEmail() : ''));
        $settings->set('easyadmin_mail_redirect_to', $email);
        $settings->set('easyadmin_mail_test_copy', $email ? 'redirect' : 'capture');
        $messenger->addSuccess($email
            ? new PsrMessage('All the emails are now redirected to {email}.', ['email' => $email]) // @translate
            : new PsrMessage('All the emails are now captured in files, without being sent.')); // @translate

        // A preprod shows the real files, served by the production.
        if ($this->hasLocalOriginalFiles()) {
            $messenger->addNotice(new PsrMessage(
                'The original files are present, so they are served locally.' // @translate
            ));
        } elseif ($settings->get('easyadmin_local_store_base_uri')) {
            $messenger->addNotice(new PsrMessage(
                'The files are already served by another server: {url}', // @translate
                ['url' => $settings->get('easyadmin_local_store_base_uri')]
            ));
        } elseif ($originalHost) {
            $baseUri = 'https://' . $originalHost . '/files';
            $settings->set('easyadmin_local_store_base_uri', $baseUri);
            $settings->set('easyadmin_local_store_fake_images', '');
            $messenger->addSuccess(new PsrMessage(
                'The files are now served by the production ({url}): check the url and the access rights.', // @translate
                ['url' => $baseUri]
            ));
        } else {
            $messenger->addWarning(new PsrMessage(
                'The original files are missing and the host of the production is unknown: set the base url of the files in the main settings.' // @translate
            ));
        }

        $this->removeStatisticsTrackers();
        $this->removeExternalServices();
        $this->adaptSettingsHostForTest();
    }

    /**
     * Adapt the settings for a test copy of a site.
     *
     * The copy is distinguished at first glance, the errors are displayed and
     * the statistics are no longer sent to the analytics server of the site.
     */
    protected function adaptSettingsForTest(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $messenger = $this->messenger();

        $title = (string) $settings->get('installation_title', '');
        if (mb_strpos($title, 'TEST') === 0) {
            $messenger->addNotice(new PsrMessage(
                'The installation title already starts with « TEST »: {title}', // @translate
                ['title' => $title]
            ));
        } else {
            $newTitle = trim('TEST ' . $title);
            $settings->set('installation_title', $newTitle);
            $messenger->addSuccess(new PsrMessage(
                'The installation title is now: {title}', // @translate
                ['title' => $newTitle]
            ));
        }

        // A color already chosen is kept.
        if (!$settings->get('easyadmin_admin_color')) {
            $settings->set('easyadmin_admin_color', self::TEST_BOARD_COLOR);
            $messenger->addSuccess(new PsrMessage(
                'The admin interface is now colored ({color}).', // @translate
                ['color' => self::TEST_BOARD_COLOR]
            ));
        }

        if ($settings->get('easyadmin_display_exception') !== 'all') {
            $settings->set('easyadmin_display_exception', 'all');
            $messenger->addSuccess(new PsrMessage(
                'The errors are now displayed on screen for anybody.' // @translate
            ));
        }

        // The real users of the copy should not receive the emails of the tests,
        // so they are redirected to the administrator who adapts the copy.
        if (!$settings->get('easyadmin_mail_test_copy')) {
            $user = $services->get('Omeka\AuthenticationService')->getIdentity();
            $email = $settings->get('easyadmin_mail_redirect_to') ?: ($user ? $user->getEmail() : '');
            $settings->set('easyadmin_mail_redirect_to', $email);
            $settings->set('easyadmin_mail_test_copy', 'redirect');
            $messenger->addSuccess($email
                ? new PsrMessage('All the emails are now redirected to {email}.', ['email' => $email]) // @translate
                : new PsrMessage('All the emails are now captured in files, without being sent.')); // @translate
        }

        // A copy has generally no files, so the images are replaced by grey
        // placeholders, unless the files are served from another server or are
        // copied too.
        if ($this->hasLocalOriginalFiles()) {
            $messenger->addNotice(new PsrMessage(
                'The original files are present, so the images are kept.' // @translate
            ));
        } elseif (!$settings->get('easyadmin_local_store_base_uri')
            && !$settings->get('easyadmin_local_store_fake_images')
        ) {
            $settings->set('easyadmin_local_store_fake_images', 'placeholder');
            $messenger->addSuccess(new PsrMessage(
                'The images are now replaced by grey placeholders. Set the base url of the files or the images of Wikipedia in the settings if needed.' // @translate
            ));
        }

        $this->removeStatisticsTrackers();
        $this->removeExternalServices();
        $this->adaptSettingsHostForTest();
    }

    /**
     * Empty the statistics trackers, so the visits of a copy are not sent to
     * the analytics server of the original site.
     */
    protected function removeStatisticsTrackers(): void
    {
        $connection = $this->getEvent()->getApplication()->getServiceManager()->get('Omeka\Connection');

        // Tracking scripts and server-side tracker, with its site and its
        // token, that is a secret of the analytics server of the original site.
        $trackers = $connection->executeStatement(
            'UPDATE setting SET value = ? WHERE id IN (?) AND value NOT IN (?)',
            ['""', ['analyticssnippet_inline_public', 'analyticssnippet_inline_admin', 'analyticssnippetpiwik_tracker_url', 'analyticssnippetpiwik_site_id', 'analyticssnippetpiwik_token_auth'], ['""', 'null', '']],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        ) + $connection->executeStatement(
            'UPDATE site_setting SET value = ? WHERE id IN (?) AND value NOT IN (?)',
            ['""', ['analyticssnippet_inline_public', 'analyticssnippet_inline_admin'], ['""', 'null', '']],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        );
        if ($trackers) {
            $this->messenger()->addSuccess(new PsrMessage(
                'The statistics trackers were removed ({count} settings), so the visits of this copy are not sent to the analytics server of the original site.', // @translate
                ['count' => $trackers]
            ));
        }
    }

    /**
     * Empty the external services where a copy would write in place of the
     * original site, for example the wiki of the transcriptions of Scripto.
     */
    protected function removeExternalServices(): void
    {
        $settings = $this->getEvent()->getApplication()->getServiceManager()->get('Omeka\Settings');
        foreach (['scripto_apiurl'] as $key) {
            if ($settings->get($key)) {
                $settings->set($key, '');
                $this->messenger()->addSuccess(new PsrMessage(
                    'The setting "{setting}" was emptied, so this copy does not write in the external service of the original site.', // @translate
                    ['setting' => $key]
                ));
            }
        }
    }

    /**
     * Replace the host of the original site by the current one in the settings
     * that identify the server, like the base url of the image server, used in
     * the iiif urls, and the namespace of the oai-pmh repository.
     */
    protected function adaptSettingsHostForTest(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');
        $messenger = $this->messenger();

        $serverUrl = (string) $this->viewHelpers()->get('ServerUrl')->__invoke();
        $currentHost = strtolower((string) parse_url($serverUrl, PHP_URL_HOST));

        foreach (['imageserver_base_url', 'oaipmhrepository_namespace_id'] as $key) {
            $value = (string) $settings->get($key, '');
            $host = strtolower((string) (str_contains($value, '//') ? parse_url($value, PHP_URL_HOST) : $value));
            if ($host === '' || $host === $currentHost) {
                continue;
            }
            if ($currentHost === '') {
                $messenger->addWarning(new PsrMessage(
                    'The setting "{setting}" uses the host of another server ({host}): set it manually for this copy.', // @translate
                    ['setting' => $key, 'host' => $host]
                ));
                continue;
            }
            $newValue = str_contains($value, '//')
                ? rtrim($serverUrl, '/') . '/' . ltrim((string) parse_url($value, PHP_URL_PATH), '/')
                : $currentHost;
            $settings->set($key, $newValue);
            $messenger->addSuccess(new PsrMessage(
                'The setting "{setting}" now uses the host of this server: {value}.', // @translate
                ['setting' => $key, 'value' => $newValue]
            ));
        }
    }

    /**
     * Check if the original files of some media are present locally.
     *
     * Only the last media are checked, so a copy with its files is detected
     * without scanning the whole directory.
     */
    protected function hasLocalOriginalFiles(): bool
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $config = $services->get('Config');
        $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        $rows = $services->get('Omeka\Connection')->executeQuery(
            'SELECT storage_id, extension FROM media WHERE has_original = 1 AND storage_id IS NOT NULL ORDER BY id DESC LIMIT 10'
        )->fetchAllAssociative();
        foreach ($rows as $row) {
            $filename = $row['storage_id'] . ($row['extension'] === null || $row['extension'] === '' ? '' : '.' . $row['extension']);
            if (is_file($basePath . '/original/' . $filename)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Restore the settings of a test copy for the production.
     *
     * The settings saved before the adaptation are restored when they exist.
     * Else, for a copy adapted before this feature or by hand, only the values
     * set for the test are reverted, and the removed statistics trackers and
     * external services cannot be restored.
     */
    protected function adaptSettingsForProduction(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $connection = $services->get('Omeka\Connection');
        $settings = $services->get('Omeka\Settings');
        $messenger = $this->messenger();

        // The settings saved before the adaptation are the only way to get the
        // statistics trackers and the external services back.
        if ($this->restoreSettingsFromSnapshot()) {
            return;
        }
        $messenger->addWarning(new PsrMessage(
            'The settings of the production were not saved, so only the values set for the test are reverted.' // @translate
        ));

        $title = (string) $settings->get('installation_title', '');
        if (mb_strpos($title, 'TEST') === 0) {
            $newTitle = trim(mb_substr($title, 4));
            $settings->set('installation_title', $newTitle);
            $messenger->addSuccess(new PsrMessage(
                'The installation title is now: {title}', // @translate
                ['title' => $newTitle]
            ));
        }

        // A color chosen for the production is kept.
        if ($settings->get('easyadmin_admin_color') === self::TEST_BOARD_COLOR) {
            $settings->set('easyadmin_admin_color', '');
            $messenger->addSuccess(new PsrMessage(
                'The admin interface has now its default colors.' // @translate
            ));
        }

        if ($settings->get('easyadmin_display_exception')) {
            $settings->set('easyadmin_display_exception', '');
            $messenger->addSuccess(new PsrMessage(
                'The errors are no longer displayed on screen.' // @translate
            ));
        }

        if ($settings->get('easyadmin_mail_test_copy')) {
            $settings->set('easyadmin_mail_test_copy', '');
            $messenger->addSuccess(new PsrMessage(
                'The emails are now sent normally to their recipients.' // @translate
            ));
        }

        if ($settings->get('easyadmin_local_store_base_uri')
            || $settings->get('easyadmin_local_store_fake_images')
        ) {
            $settings->set('easyadmin_local_store_base_uri', '');
            $settings->set('easyadmin_local_store_fake_images', '');
            $messenger->addSuccess(new PsrMessage(
                'The files are now served locally, without fake images nor base url of another server.' // @translate
            ));
        }

        $emptyTrackers = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM setting WHERE id IN (?) AND value IN (?)',
            [['analyticssnippet_inline_public', 'analyticssnippet_inline_admin', 'analyticssnippetpiwik_tracker_url'], ['""', 'null', '']],
            [\Doctrine\DBAL\Connection::PARAM_STR_ARRAY, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        );
        if ($emptyTrackers) {
            $messenger->addWarning(new PsrMessage(
                'The statistics trackers are empty ({count} settings): set them again if needed.', // @translate
                ['count' => $emptyTrackers]
            ));
        }
    }

    /**
     * Check the mode of tiling of the module Image Server when an external image
     * server (Cantaloupe, IIPImage…) answers to the iiif urls.
     *
     * After a copy of the database, the mode may be the one of another server:
     * the module creates local tiles for each new media, while the external
     * image server serves the images and ignores them.
     */
    protected function checkSettingsImageServer(): void
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $module = $services->get('Omeka\ModuleManager')->getModule('ImageServer');
        if (!$module || $module->getState() !== \Omeka\Module\Manager::STATE_ACTIVE) {
            return;
        }

        $settings = $services->get('Omeka\Settings');
        $tileMode = $settings->get('imageserver_tile_mode', 'auto');
        if ($tileMode !== 'auto') {
            return;
        }

        $server = $settings->get('iiifserver_media_api_url') ?: $this->probeExternalImageServer();
        if (!$server) {
            return;
        }

        $this->messenger()->addWarning(new PsrMessage(
            'An external image server answers to the iiif urls ({server}), but the module Image Server creates local tiles for each new media (option "Tile processing mode" = "auto"). Set it to "external" if the external server serves all the images.', // @translate
            ['server' => $server]
        ));
    }

    /**
     * Get the name of the external image server answering to the iiif urls.
     *
     * The self request reads the headers of the response to the info.json of a
     * missing media: Omeka answers with Apache/php, an external server with its
     * own name.
     */
    protected function probeExternalImageServer(): ?string
    {
        $url = $this->viewHelpers()->get('ServerUrl')->__invoke()
            . $this->viewHelpers()->get('BasePath')->__invoke()
            . '/iiif/3/0/info.json';
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true],
        ]);
        @file_get_contents($url, false, $context);
        $headers = implode("\n", $http_response_header ?? []);
        if (stripos($headers, 'Cantaloupe') !== false || preg_match('/^Server:\s*Jetty/im', $headers)) {
            return 'Cantaloupe';
        }
        if (stripos($headers, 'IIPImage') !== false || stripos($headers, 'iipsrv') !== false) {
            return 'IIPImage';
        }
        return null;
    }

    /**
     * Audit the security and privacy of the installation: file protection, user
     * data leaks, private data leaks and dangerous settings. Read only: the
     * report is displayed as messages, nothing is modified.
     */
    protected function checkSecurity(bool $probeApi = true): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $services->get('Omeka\Connection');

        $this->securityCheckFileProtection($messenger, $services);
        $this->checkWebServer($probeApi);
        $this->securityCheckPrivateData($messenger, $connection, $services);
        $this->securityCheckUserData($messenger, $connection);
        $this->securityCheckDangerousSettings($messenger, $services);
        if ($probeApi) {
            $this->securityProbeAnonymousApi($messenger, $connection);
        }
    }

    /**
     * Add a ".htaccess" that denies web access to the sensitive directories of
     * the files directory (backups, imports, exports, logs, contributions, user
     * data…). Public media directories are never touched, and an existing
     * ".htaccess" is never overwritten. The owning module of each directory is
     * indicated when known.
     */
    protected function fixSecurityHtaccess(): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();

        $protector = $this->securityDirectoryProtector($services);
        if (!is_dir($protector->basePath())) {
            $messenger->addError(new PsrMessage(
                'The files directory was not found: {path}', // @translate
                ['path' => $protector->basePath()]
            ));
            return;
        }

        $result = $protector->protectSensitiveDirectories();

        if ($result['created']) {
            $messenger->addSuccess(new PsrMessage(
                'A ".htaccess" was added to {count} directory(ies): {list}', // @translate
                ['count' => count($result['created']), 'list' => $this->securityFormatOwners($result['created'])]
            ));
        }
        if ($result['existing']) {
            $messenger->addNotice(new PsrMessage(
                '{count} directory(ies) already have a ".htaccess" (not modified): {list}', // @translate
                ['count' => count($result['existing']), 'list' => $this->securityFormatOwners($result['existing'])]
            ));
        }
        if ($result['failed']) {
            $messenger->addError(new PsrMessage(
                'A ".htaccess" could not be written in {count} directory(ies) (check permissions): {list}', // @translate
                ['count' => count($result['failed']), 'list' => $this->securityFormatOwners($result['failed'])]
            ));
        }
        if (!$result['created'] && !$result['existing'] && !$result['failed']) {
            $messenger->addNotice('No sensitive directory to protect was found.'); // @translate
        }
    }

    protected function securityCheckFileProtection($messenger, $services): void
    {
        $protector = $this->securityDirectoryProtector($services);
        if (!is_dir($protector->basePath())) {
            $messenger->addWarning(new PsrMessage(
                'The files directory was not found: {path}', // @translate
                ['path' => $protector->basePath()]
            ));
            return;
        }

        $audit = $protector->audit();

        if ($audit['php']) {
            sort($audit['php']);
            $messenger->addError(new PsrMessage(
                'The files directory contains executable php file(s), which is a code execution risk: {list}. Remove them and forbid php execution under "files/".', // @translate
                ['list' => implode(', ', $audit['php'])]
            ));
        }
        if ($audit['sensitive']) {
            $messenger->addWarning(new PsrMessage(
                'Sensitive directories without a ".htaccess" are publicly accessible (backups, imports, exports, logs…): {list}. Use the fix to protect them.', // @translate
                ['list' => $this->securityFormatOwners($audit['sensitive'])]
            ));
        }
        if ($audit['unknown']) {
            sort($audit['unknown']);
            $messenger->addNotice(new PsrMessage(
                'Other directories of "files/" have no ".htaccess"; review whether they should be public (no ".htaccess" is added automatically, as they may serve public files): {list}', // @translate
                ['list' => implode(', ', $audit['unknown'])]
            ));
        }
        if (!$audit['php'] && !$audit['sensitive']) {
            $messenger->addSuccess('File protection: no sensitive directory left publicly accessible.'); // @translate
        }
    }

    /**
     * The directory protector for the files directory, with the map of the
     * directories owned by a module (from the settings storing a path).
     */
    protected function securityDirectoryProtector($services): \EasyAdmin\Stdlib\FileDirectoryProtector
    {
        $config = $services->get('Config');
        $basePath = $config['file_store']['local']['base_path'] ?? null;
        $basePath = $basePath ?: (OMEKA_PATH . '/files');
        $owners = \EasyAdmin\Stdlib\FileDirectoryProtector::buildOwnerMap($services->get('Omeka\Connection'));
        return new \EasyAdmin\Stdlib\FileDirectoryProtector($basePath, $owners, $services->get('Common\DirectoryManager'));
    }

    /**
     * Format a map of directory name => owner module as "name (module X)".
     */
    protected function securityFormatOwners(array $ownersMap): string
    {
        $lines = [];
        foreach ($ownersMap as $name => $owner) {
            $lines[] = $owner === null
                ? $name
                : sprintf('%s (module %s)', $name, $owner);
        }
        sort($lines);
        return implode(', ', $lines);
    }

    protected function securityCheckPrivateData($messenger, $connection, $services): void
    {
        $privateItems = (int) $connection->executeQuery('SELECT COUNT(*) FROM item i JOIN resource r ON r.id = i.id WHERE r.is_public = 0')->fetchOne();
        $privateMedia = (int) $connection->executeQuery('SELECT COUNT(*) FROM media m JOIN resource r ON r.id = m.id WHERE r.is_public = 0')->fetchOne();
        $privateValues = (int) $connection->executeQuery('SELECT COUNT(*) FROM value WHERE is_public = 0')->fetchOne();

        $messenger->addNotice(new PsrMessage(
            'Private data: {items} private items, {media} private media, {values} private values.', // @translate
            ['items' => $privateItems, 'media' => $privateMedia, 'values' => $privateValues]
        ));

        // A public media whose item is private is reachable while its item is
        // not: its file and metadata leak out of the private item.
        $publicMediaPrivateItem = (int) $connection->executeQuery(
            'SELECT COUNT(*) FROM media m'
            . ' JOIN resource mr ON mr.id = m.id'
            . ' JOIN resource ir ON ir.id = m.item_id'
            . ' WHERE mr.is_public = 1 AND ir.is_public = 0'
        )->fetchOne();
        if ($publicMediaPrivateItem) {
            $messenger->addWarning(new PsrMessage(
                '{count} public media belong to a private item: their file and metadata leak. Set them private or make the item public.', // @translate
                ['count' => $publicMediaPrivateItem]
            ));
        }

        // The original files of private media stay in the public files
        // directory: they are directly downloadable unless a module (Access)
        // routes them through an access control.
        $privateMediaWithFile = (int) $connection->executeQuery('SELECT COUNT(*) FROM media m JOIN resource r ON r.id = m.id WHERE r.is_public = 0 AND m.has_original = 1')->fetchOne();
        if ($privateMediaWithFile) {
            /** @var \Omeka\Module\Manager $moduleManager */
            $moduleManager = $services->get('Omeka\ModuleManager');
            $access = $moduleManager->getModule('Access');
            $accessActive = $access && $access->getState() === \Omeka\Module\Manager::STATE_ACTIVE;
            if ($accessActive) {
                $messenger->addNotice(new PsrMessage(
                    '{count} private media have an original file. The module Access is active, so their direct download should be controlled; check its configuration.', // @translate
                    ['count' => $privateMediaWithFile]
                ));
            } else {
                $messenger->addWarning(new PsrMessage(
                    '{count} private media have an original file directly downloadable from "files/original/": no module protects private files. Install and configure the module Access.', // @translate
                    ['count' => $privateMediaWithFile]
                ));
            }
        }
    }

    protected function securityCheckUserData($messenger, $connection): void
    {
        $placeholder = (int) $connection->executeQuery("SELECT COUNT(*) FROM user WHERE email LIKE '%@example.%' OR email LIKE '%@example.org'")->fetchOne();
        if ($placeholder) {
            $messenger->addWarning(new PsrMessage(
                '{count} user(s) have a placeholder email (@example.*): remove test accounts or set real emails.', // @translate
                ['count' => $placeholder]
            ));
        }

        $admins = (int) $connection->executeQuery("SELECT COUNT(*) FROM user WHERE role IN ('global_admin', 'site_admin') AND is_active = 1")->fetchOne();
        $messenger->addNotice(new PsrMessage(
            'User accounts: {admins} active administrators. Apply the least privilege principle and review them.', // @translate
            ['admins' => $admins]
        ));

        $apiKeys = (int) $connection->executeQuery('SELECT COUNT(*) FROM api_key')->fetchOne();
        if ($apiKeys) {
            $messenger->addWarning(new PsrMessage(
                '{count} api key(s) are registered: they are long lived credentials, revoke the unused ones.', // @translate
                ['count' => $apiKeys]
            ));
        }
    }

    protected function securityCheckDangerousSettings($messenger, $services): void
    {
        /** @var \Omeka\Settings\Settings $settings */
        $settings = $services->get('Omeka\Settings');
        $config = $services->get('Config');

        $dangerous = [];
        if ($settings->get('easyadmin_disable_csrf')) {
            $dangerous[] = 'easyadmin_disable_csrf';
        }
        if ($settings->get('easyadmin_display_exception')) {
            $dangerous[] = 'easyadmin_display_exception';
        }
        if ($settings->get('easyadmin_local_path_any') || $settings->get('easyadmin_local_path_any_files')) {
            $dangerous[] = 'easyadmin_local_path_any';
        }
        if ($settings->get('disable_file_validation')) {
            $dangerous[] = 'disable_file_validation';
        }
        if (!empty($config['view_manager']['display_exceptions'])) {
            $dangerous[] = 'view_manager.display_exceptions';
        }
        if (!empty($config['view_manager']['display_not_found_reason'])) {
            $dangerous[] = 'view_manager.display_not_found_reason';
        }

        if ($dangerous) {
            $messenger->addError(new PsrMessage(
                'Dangerous settings are enabled and should be disabled in production: {list}', // @translate
                ['list' => implode(', ', $dangerous)]
            ));
        } else {
            $messenger->addSuccess('Settings: no dangerous option enabled.'); // @translate
        }

        $cookieOptions = $config['session']['config']['options'] ?? [];
        $cookieWarnings = [];
        if (empty($cookieOptions['cookie_httponly'])) {
            $cookieWarnings[] = 'cookie_httponly';
        }
        if (empty($cookieOptions['cookie_secure'])) {
            $cookieWarnings[] = 'cookie_secure';
        }
        if ($cookieWarnings) {
            $messenger->addNotice(new PsrMessage(
                'Session cookie hardening is not enforced in the configuration ({list}); make sure it is set at the server level (https only, http only).', // @translate
                ['list' => implode(', ', $cookieWarnings)]
            ));
        }
    }

    /**
     * Best effort probe: query the api anonymously to check that users and
     * private resources are not readable without authentication. It is a
     * separate http request, so it is not authenticated by the current session.
     */
    protected function securityProbeAnonymousApi($messenger, $connection): void
    {
        try {
            $request = $this->getRequest();
            $uri = $request->getUri();
            $port = $uri->getPort();
            $base = $uri->getScheme() . '://' . $uri->getHost()
                . ($port && !in_array($port, [80, 443], true) ? ':' . $port : '');
            $apiBase = $base . rtrim($request->getBasePath(), '/') . '/api';

            $client = new \Laminas\Http\Client(null, ['timeout' => 5, 'sslverifypeer' => false]);

            // Anonymous access to the list of users must not expose emails.
            $response = $client->setUri($apiBase . '/users')->setMethod('GET')->send();
            if ($response->isSuccess()) {
                $users = json_decode($response->getBody(), true);
                $leak = is_array($users) && array_filter($users, fn ($u) => !empty($u['o:email']));
                if ($leak) {
                    $messenger->addError('Privacy leak: the api exposes user emails to anonymous requests (/api/users).'); // @translate
                } else {
                    $messenger->addSuccess('Api probe: anonymous access to users does not expose emails.'); // @translate
                }
            } else {
                $messenger->addSuccess('Api probe: anonymous access to users is forbidden.'); // @translate
            }

            // Anonymous access to a private item must be forbidden.
            $privateItemId = $connection->executeQuery('SELECT i.id FROM item i JOIN resource r ON r.id = i.id WHERE r.is_public = 0 LIMIT 1')->fetchOne();
            if ($privateItemId) {
                $response = $client->setUri($apiBase . '/items/' . $privateItemId)->setMethod('GET')->send();
                if ($response->isSuccess()) {
                    $messenger->addError(new PsrMessage(
                        'Privacy leak: the private item #{id} is readable by anonymous requests through the api.', // @translate
                        ['id' => $privateItemId]
                    ));
                } else {
                    $messenger->addSuccess('Api probe: anonymous access to a private item is forbidden.'); // @translate
                }
            }
        } catch (\Throwable $e) {
            $messenger->addNotice(new PsrMessage(
                'The anonymous api probe could not be run ({message}); check the api access manually.', // @translate
                ['message' => $e->getMessage()]
            ));
        }
    }

    /**
     * Check the PHP-CLI used to run the background jobs: the configured path
     * (or the auto-detected one), whether it is valid (the cause of the error
     * "PHP-CLI error: invalid PHP path"), whether its version matches the web
     * server, and whether it has the extensions required by the jobs. It then
     * scans the usual locations and suggests the correct path to configure.
     */
    /**
     * @param bool $withPathNotice Notice when the path is auto-detected, that
     *   is checked by the performance checks during the install checks.
     */
    protected function checkPhpCli(bool $withPathNotice = true): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();
        $services = $this->getEvent()->getApplication()->getServiceManager();

        $strategyClass = get_class($services->get('Omeka\Job\Dispatcher')->getDispatchStrategy());
        $checker = new \EasyAdmin\Stdlib\JobCliChecker(
            $services->get('Omeka\Cli'),
            $services->get('Config'),
            $strategyClass
        );
        $r = $checker->check();

        $webVersion = $r['web']['version'];
        $webMajorMinor = $r['web']['majorMinor'];

        // Dispatch strategy: synchronous jobs do not use the PHP-CLI at all.
        if ($r['dispatchStrategy'] !== null && stripos($r['dispatchStrategy'], 'Synchronous') !== false) {
            $messenger->addNotice('Jobs use the "Synchronous" strategy: they run in the web process and do not use the PHP-CLI, so this check is only informational.'); // @translate
        }

        // Without proc_open/exec no job can even be started.
        if (!$r['canSpawn']['ok']) {
            $messenger->addError('The web PHP cannot spawn a process ("proc_open" and "exec" are both disabled); no background job can start, whatever the PHP-CLI path. Remove one of them from "disable_functions".'); // @translate
        }

        // A lost exit code makes every command look failed.
        if ($r['exitCodeLost']) {
            if ($r['recommendedStrategy']) {
                $messenger->addError(new PsrMessage(
                    'The server loses the exit code of the commands run with "{strategy}" (status -1 although the command succeeded), so Omeka considers that every command failed and no job can start. Set the key ["cli"]["execute_strategy"] to "{recommended}" in config/local.config.php.', // @translate
                    ['strategy' => $r['executeStrategy'], 'recommended' => $r['recommendedStrategy']]
                ));
            } else {
                $messenger->addError(new PsrMessage(
                    'The server loses the exit code of the commands run with "{strategy}" (status -1 although the command succeeded), so Omeka considers that every command failed and no job can start. No other strategy returns it, so the configuration of the server must be fixed.', // @translate
                    ['strategy' => $r['executeStrategy']]
                ));
            }
        }

        // Configured or auto-detected path.
        if ($r['configured'] && $r['effective'] === false) {
            $messenger->addError(new PsrMessage(
                'The configured PHP-CLI path is invalid ({reason}): {path}. This is the cause of the error "PHP-CLI error: invalid PHP path"; jobs cannot run.', // @translate
                ['reason' => $this->translate($r['invalidReason'] ?? 'the path is invalid'), 'path' => $r['configured']] // @translate
            ));
        } elseif ($r['auto']) {
            if ($r['effective'] === false && $r['detected']) {
                $messenger->addError(new PsrMessage(
                    'No PHP-CLI path is configured and its auto-detection failed because of the lost exit code, although PHP exists: {path}. Set the key ["cli"]["phpcli_path"] to it in config/local.config.php.', // @translate
                    ['path' => $r['detected']]
                ));
            } elseif ($r['effective'] === false) {
                $messenger->addError('No PHP-CLI path is configured and none could be auto-detected ("command -v php" failed); jobs cannot run.'); // @translate
            } elseif ($withPathNotice) {
                $messenger->addNotice(new PsrMessage(
                    'No PHP-CLI path is configured; Omeka auto-detects "{path}". It is safer to set it explicitly to the binary matching the web version.', // @translate
                    ['path' => $r['effective']]
                ));
            }
        }

        $messenger->addNotice(new PsrMessage(
            'Web PHP version (this page): {version} (SAPI {sapi}).', // @translate
            ['version' => $webVersion, 'sapi' => $r['web']['sapi']]
        ));

        // Effective binary: SAPI, version match, pdo_mysql, extensions parity.
        $binary = is_string($r['effective']) && $r['effective'] !== '' ? $r['effective'] : $r['detected'];
        if ($binary) {
            if ($r['effectiveInfo'] === null) {
                $messenger->addWarning(new PsrMessage(
                    'The PHP binary could not be executed from the web context ({path}); check open_basedir, disabled functions and permissions.', // @translate
                    ['path' => $binary]
                ));
            } else {
                if ($r['sapiIsCli'] === false) {
                    $messenger->addWarning(new PsrMessage(
                        'The configured PHP binary uses the "{sapi}" SAPI, not CLI ({path}); php-cgi and php-fpm binaries emit headers and mishandle arguments (perform-job.php reads them with getopt, empty under cgi, so the job exits and stays "starting"). Prefer a php-cli binary.', // @translate
                        ['sapi' => $r['effectiveInfo']['sapi'], 'path' => $binary]
                    ));
                }
                if ($r['versionMatch']) {
                    $messenger->addSuccess(new PsrMessage(
                        'The PHP-CLI version ({cli}) matches the web version ({web}): {path}.', // @translate
                        ['cli' => $r['effectiveInfo']['version'], 'web' => $webVersion, 'path' => $binary]
                    ));
                } else {
                    $messenger->addError(new PsrMessage(
                        'The PHP-CLI version ({cli}) differs from the web version ({web}); jobs may fail or behave differently (deprecations, missing extensions, serialization). Configure a PHP {major} binary. Current path: {path}.', // @translate
                        ['cli' => $r['effectiveInfo']['version'], 'web' => $webVersion, 'major' => $webMajorMinor, 'path' => $binary]
                    ));
                }
                if ($r['hasPdoMysql'] === false) {
                    $messenger->addError(new PsrMessage(
                        'The PHP binary {path} is missing the extension "pdo_mysql", required by jobs to access the database.', // @translate
                        ['path' => $binary]
                    ));
                }
                if ($r['missingExtensions']) {
                    $messenger->addWarning(new PsrMessage(
                        'The PHP-CLI is missing {count} extension(s) loaded on the web (jobs run the full application, so it should have the same): {list}.', // @translate
                        ['count' => count($r['missingExtensions']), 'list' => implode(', ', $r['missingExtensions'])]
                    ));
                }
            }
        }

        // open_basedir: binaries outside the perimeter are invisible and
        // unusable.
        if ($r['openBasedir']) {
            $messenger->addNotice(new PsrMessage(
                'open_basedir is active on the web ({dirs}); a PHP binary outside this perimeter is neither testable nor usable by jobs. If the correct binary is outside, add its directory to open_basedir.', // @translate
                ['dirs' => implode(', ', $r['openBasedir'])]
            ));
        }

        // Candidates found on the usual locations.
        $lines = [];
        foreach ($r['candidates'] as $candidate) {
            if ($candidate['status'] === 'outside_openbasedir') {
                $lines[] = sprintf('%s — outside open_basedir (add its directory to the perimeter to use it)', $candidate['path']);
            } elseif ($candidate['status'] === 'not_executable') {
                $lines[] = sprintf('%s — not executable in this context', $candidate['path']);
            } else {
                $lines[] = sprintf(
                    '%s — %s (%s)%s%s',
                    $candidate['path'],
                    $candidate['version'],
                    $candidate['sapi'] !== '' ? $candidate['sapi'] : 'unknown',
                    $candidate['pdo'] === false ? ' (no pdo_mysql)' : '',
                    $candidate['ok'] ? ($candidate['cli'] ? ' [recommended]' : ' [usable, cgi]') : ''
                );
            }
        }
        if ($lines) {
            $message = new PsrMessage(
                "Available PHP binaries:\n{list}", // @translate
                ['list' => '<br/>' . implode('<br/>', array_map('htmlspecialchars', $lines))]
            );
            $message->setEscapeHtml(false);
            $messenger->addNotice($message);
        }

        if ($r['recommendedCli'] !== null && $r['recommendedCli'] !== $r['effective']) {
            $messenger->addSuccess(new PsrMessage(
                'Recommended PHP-CLI path (matches the web version {web} and has pdo_mysql): {path}. Set the key ["cli"]["phpcli_path"] to it in config/local.config.php, then reload php-fpm.', // @translate
                ['web' => $webVersion, 'path' => $r['recommendedCli']]
            ));
        } elseif ($r['recommendedCli'] === null && $r['recommendedCgi'] !== null) {
            $messenger->addWarning(new PsrMessage(
                'No php-cli binary was found, only a php-cgi one ({path}); a php-cli binary is strongly preferred for jobs. If you must use it, set ["cli"]["phpcli_path"] to it and verify that jobs actually complete.', // @translate
                ['path' => $r['recommendedCgi']]
            ));
        } elseif ($r['recommendedCli'] === null) {
            $messenger->addWarning(new PsrMessage(
                'No PHP {major} binary with pdo_mysql was found in the usual locations; install one or set the path manually.', // @translate
                ['major' => $webMajorMinor]
            ));
        }
    }

    /**
     * Dispatch a trivial job through the real strategy, to test the whole
     * background pipeline end to end (the only decisive check).
     */
    protected function testPhpCliJob(): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();
        try {
            $job = $this->jobDispatcher()->dispatch(\EasyAdmin\Job\JobCliTest::class);
        } catch (\Throwable $e) {
            $messenger->addError(new PsrMessage(
                'The test job could not be dispatched ({message}). Fix the PHP-CLI configuration (check the audit above).', // @translate
                ['message' => $e->getMessage()]
            ));
            return;
        }
        if (!$job) {
            $messenger->addError('The test job could not be dispatched.'); // @translate
            return;
        }
        $urlPlugin = $this->url();
        $message = new PsrMessage(
            'Test job dispatched ({link_job}#{job_id}{link_end}). If it reaches the status "completed", the background pipeline works; if it stays "starting", the PHP-CLI ran but could not bootstrap (version, extensions, database, or getopt under a cgi SAPI).', // @translate
            [
                'link_job' => sprintf('<a href="%s">', htmlspecialchars($urlPlugin->fromRoute('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                'job_id' => $job->getId(),
                'link_end' => '</a>',
            ]
        );
        $message->setEscapeHtml(false);
        $messenger->addSuccess($message);
    }

    protected function checkMail(array $options): void
    {
        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $this->messenger();

        /** @var \EasyAdmin\Mvc\Controller\Plugin\CheckMailer $checkMailer */
        $checkMailer = $this->checkMailer();

        // Get the services (needed for mailer).
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get('Omeka\Settings');

        // Get and display configuration summary.
        $configSummary = $checkMailer->getConfigSummary();
        $configHtml = implode('<br/>', array_map('strval', $configSummary));
        $message = new PsrMessage(
            "Current email configuration:\n{config}", // @translate
            ['config' => '<br/>' . $configHtml]
        );
        $message->setEscapeHtml(false);
        $messenger->addSuccess($message);

        $this->checkMailRecipients();

        // Check dns records if requested.
        $checkDns = !empty($options['check_dns']);
        if ($checkDns) {
            $checkMailer->checkDnsWithMessages($options);
        }

        // Send test email if recipient is provided.
        $recipient = trim($options['recipient'] ?? '');
        if (empty($recipient)) {
            $messenger->addNotice('No recipient email provided. Test email was not sent.'); // @translate
            return;
        }

        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $messenger->addError(new PsrMessage(
                'Invalid recipient email address: {email}', // @translate
                ['email' => $recipient]
            ));
            return;
        }

        // Send test email.
        try {
            /** @var \Omeka\Stdlib\Mailer $mailer */
            $mailer = $services->get('Omeka\Mailer');
            $installationTitle = $settings->get('installation_title', 'Omeka S');

            $subject = new PsrMessage(
                '[{title}] Test email', // @translate
                ['title' => $installationTitle]
            );
            $body = new PsrMessage(
                "This is a test email from {title}.\n\nEmail configuration:\n{config}\n\nSent at: {datetime}", // @translate
                ['title' => $installationTitle, 'config' => implode("\n", $configSummary), 'datetime' => date('Y-m-d H:i:s T')]
            );

            $message = $mailer->createMessage();
            $message->addTo($recipient)
                ->setSubject($subject->setTranslator($this->translator()))
                ->setBody($body->setTranslator($this->translator()));

            $mailer->send($message);

            $messenger->addSuccess(new PsrMessage(
                'Test email successfully sent to {email}.', // @translate
                ['email' => $recipient]
            ));
        } catch (\Throwable $e) {
            $messenger->addError(new PsrMessage(
                'Failed to send test email: {error}', // @translate
                ['error' => $e->getMessage()]
            ));

            // Diagnose ssl/tls mismatch from the error message.
            $errorMsg = $e->getMessage();
            $mailConfig = $services->get('Config')['mail'] ?? [];
            $transportOptions = $mailConfig['transport']['options'] ?? [];
            $ssl = $transportOptions['connection_config']['ssl'] ?? null;
            $port = $transportOptions['port'] ?? null;
            if ($ssl && (
                stripos($errorMsg, 'ssl') !== false
                || stripos($errorMsg, 'tls') !== false
                || stripos($errorMsg, 'crypto') !== false
                || stripos($errorMsg, 'connect') !== false
            )) {
                $alternative = $ssl === 'tls' ? 'ssl' : 'tls';
                $altPort = $ssl === 'tls' ? 465 : 587;
                $messenger->addNotice(new PsrMessage(
                    'Hint: Your current security setting is "ssl" => "{current}" (port {port}). A common fix is to try "ssl" => "{alternative}" with port {alt_port}.', // @translate
                    ['current' => $ssl, 'port' => $port ?: '?', 'alternative' => $alternative, 'alt_port' => $altPort]
                ));
            }
        }
    }
}
