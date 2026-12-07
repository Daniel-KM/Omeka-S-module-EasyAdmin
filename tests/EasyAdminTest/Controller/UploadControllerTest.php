<?php declare(strict_types=1);

namespace EasyAdminTest\Controller;

use EasyAdminTest\EasyAdminTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Upload of files by chunks with a csrf token.
 *
 * A refused request should be clear for the browser, and the token should be
 * renewed after a new login in another tab, else the upload stops with a burst
 * of refused requests, that the firewall of the server may take for an attack.
 */
class UploadControllerTest extends AbstractHttpControllerTestCase
{
    use EasyAdminTestTrait;

    /**
     * @var string|null
     */
    protected $disableCsrf;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $settings = $this->getApplication()->getServiceManager()->get('Omeka\Settings');
        $this->disableCsrf = $settings->get('easyadmin_disable_csrf');
        $settings->set('easyadmin_disable_csrf', false);
    }

    public function tearDown(): void
    {
        $this->getApplication()->getServiceManager()->get('Omeka\Settings')
            ->set('easyadmin_disable_csrf', $this->disableCsrf);
        $this->logout();
        parent::tearDown();
    }

    public function testChunkWithAnInvalidTokenIsRefused(): void
    {
        $this->dispatchChunk('invalid-token');
        $this->assertResponseStatusCode(403);
        $json = json_decode($this->getResponse()->getBody(), true);
        $this->assertSame(403, $json['code'] ?? null);
        $this->assertStringContainsString('CSRF', (string) ($json['message'] ?? ''));
    }

    public function testChunkWithoutLoginIsRefused(): void
    {
        $token = $this->newToken();
        $this->logout();
        $this->dispatchChunk($token);
        // The admin redirects to the login page.
        $this->assertResponseStatusCode(302);
    }

    public function testChunkWithAValidTokenPassesTheChecks(): void
    {
        $this->dispatchChunk($this->newToken());
        // The chunk is not stored yet, so Flow.js should send it.
        $this->assertResponseStatusCode(204);
    }

    public function testNewTokenForAnAjaxRequest(): void
    {
        $this->dispatch('/admin/easy-admin/upload/csrf', 'GET', [], true);
        $this->assertResponseStatusCode(200);
        $json = json_decode($this->getResponse()->getBody(), true);
        $this->assertNotEmpty($json['csrf'] ?? null);
    }

    public function testNoTokenWithoutAjaxNorLogin(): void
    {
        $this->dispatch('/admin/easy-admin/upload/csrf');
        $this->assertResponseStatusCode(403);

        $this->reset();
        $this->logout();
        $this->dispatch('/admin/easy-admin/upload/csrf', 'GET', [], true);
        $this->assertNotSame(200, $this->getResponseStatusCode());
    }

    /**
     * The token given to the script is accepted for the next chunks.
     */
    public function testRenewedTokenIsAcceptedForTheChunks(): void
    {
        $this->dispatch('/admin/easy-admin/upload/csrf', 'GET', [], true);
        $token = json_decode($this->getResponse()->getBody(), true)['csrf'] ?? '';

        $this->nextRequest();
        $this->dispatchChunk($token);
        // The chunk is not stored yet, so Flow.js should send it.
        $this->assertResponseStatusCode(204);
    }

    /**
     * Another form with a token, for example in another tab, keeps the token of
     * the page of the upload valid.
     */
    public function testTokenRemainsValidAfterAnotherForm(): void
    {
        $token = $this->newToken();
        $this->newToken();
        $this->getApplication()->getServiceManager()->get('FormElementManager')
            ->get(\Omeka\Form\ResourceForm::class)->get('csrf')->getValue();

        $this->dispatchChunk($token);
        // The chunk is not stored yet, so Flow.js should send it.
        $this->assertResponseStatusCode(204);
    }

    /**
     * A new session, for example after a login in another tab, refuses the old
     * token, but a renewed token is accepted.
     */
    public function testNewSessionRefusesTheOldTokenButAcceptsARenewedOne(): void
    {
        $token = $this->newToken();
        // The tokens are stored in the session, that is replaced on login.
        unset($_SESSION['Laminas_Validator_Csrf_salt_csrf']);

        $this->dispatchChunk($token);
        $this->assertResponseStatusCode(403);

        $this->nextRequest();
        $this->dispatch('/admin/easy-admin/upload/csrf', 'GET', [], true);
        $renewed = json_decode($this->getResponse()->getBody(), true)['csrf'] ?? '';
        $this->assertNotSame($token, $renewed);

        $this->nextRequest();
        $this->dispatchChunk($renewed);
        // The chunk is not stored yet, so Flow.js should send it.
        $this->assertResponseStatusCode(204);
    }

    public function testRolesAllowedToUploadCanRenewTheToken(): void
    {
        /** @var \Omeka\Permissions\Acl $acl */
        $acl = $this->getApplication()->getServiceManager()->get('Omeka\Acl');
        foreach (['editor', 'reviewer', 'author'] as $role) {
            $this->assertTrue($acl->isAllowed($role, 'EasyAdmin\Controller\Upload', 'index'), $role);
            $this->assertTrue($acl->isAllowed($role, 'EasyAdmin\Controller\Upload', 'csrf'), $role);
        }
        $this->assertFalse($acl->isAllowed('researcher', 'EasyAdmin\Controller\Upload', 'csrf'));
    }

    /**
     * Prepare another request of the same session: the reset of the test case
     * clears the session, where the tokens are stored.
     */
    protected function nextRequest(): void
    {
        $session = $_SESSION ?? [];
        $this->reset();
        $_SESSION = $session;
        $this->loginAdmin();
    }

    protected function newToken(): string
    {
        return (new \Laminas\Form\Element\Csrf('csrf'))->getValue();
    }

    /**
     * Send the test request of a first chunk, as Flow.js does before the post.
     */
    protected function dispatchChunk(string $token): void
    {
        $host = $this->getApplication()->getServiceManager()->get('ViewHelperManager')
            ->get('ServerUrl')->getHost();
        $headers = $this->getRequest()->getHeaders();
        $headers->addHeaderLine('X-Csrf', $token);
        if ($host) {
            $headers->addHeaderLine('Host', $host);
        }
        $this->dispatch('/admin/easy-admin/upload', 'GET', [
            'flowChunkNumber' => 1,
            'flowChunkSize' => 1000000,
            'flowCurrentChunkSize' => 5,
            'flowTotalSize' => 5,
            'flowIdentifier' => 'test-' . bin2hex(random_bytes(4)),
            'flowFilename' => 'test.txt',
            'flowRelativePath' => 'test.txt',
            'flowTotalChunks' => 1,
        ]);
    }
}
