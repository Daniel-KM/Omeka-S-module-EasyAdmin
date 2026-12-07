<?php declare(strict_types=1);

namespace EasyAdminTest\Job;

use Omeka\Entity\Job;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * The results of the checks use the module Spreadsheet when it is available,
 * else a file in "files/check".
 */
class AbstractCheckOutputTest extends AbstractHttpControllerTestCase
{
    /**
     * @var string|null
     */
    protected $filepath;

    public function tearDown(): void
    {
        if ($this->filepath) {
            @unlink($this->filepath);
            @unlink($this->filepath . '.json');
        }
        parent::tearDown();
    }

    public function testResultsAreWrittenWithTheAvailableOutput(): void
    {
        $services = $this->getApplication()->getServiceManager();
        $job = new Job();
        $job->setStatus(Job::STATUS_IN_PROGRESS);
        $job->setClass(TestCheck::class);
        $job->setArgs(['process' => 'test_check']);
        $entityManager = $services->get('Omeka\EntityManager');
        $entityManager->persist($job);
        $entityManager->flush();

        // The test database is recreated, so a previous output may have the
        // same job id.
        if ($services->has('Spreadsheet\Registry')) {
            $registry = $services->get('Spreadsheet\Registry');
            foreach ($registry->search(['job_id' => $job->getId()]) as $output) {
                $registry->delete($output);
            }
        }

        $check = new TestCheck($job, $services);
        $check->perform();
        $jobId = $job->getId();
        $entityManager->remove($job);
        $entityManager->flush();

        if ($services->has('Spreadsheet\Registry')) {
            $outputs = $services->get('Spreadsheet\Registry')->search(['job_id' => $jobId]);
            $this->assertCount(1, $outputs);
            $this->filepath = $outputs[0]['path'];
            $this->assertSame('complete', $outputs[0]['status']);
            $this->assertSame(2, $outputs[0]['rows']);
            $this->assertSame('item', $outputs[0]['columns'][0]['type']);
            $this->assertSame('Item', $outputs[0]['columns'][0]['label']);
        } else {
            $this->filepath = $check->getFilepath();
            $this->assertStringContainsString('/check/test_check-', $this->filepath);
        }
        $this->assertStringContainsString("1\tFirst", file_get_contents($this->filepath));
    }
}

class TestCheck extends \EasyAdmin\Job\AbstractCheck
{
    protected $columns = [
        'item' => 'Item', // @translate
        'note' => 'Note', // @translate
    ];

    public function perform(): void
    {
        parent::perform();
        $this->writeRow(['item' => 1, 'note' => 'First']);
        $this->writeRow([2, 'Second']);
        $this->finalizeOutput();
    }

    public function getFilepath(): ?string
    {
        return $this->filepath;
    }
}
