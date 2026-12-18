<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine;

use DH\Auditor\Attribute\Security;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\AuditableButUnauditedEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\AuditedEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ProviderConfigurationTrait;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

/**
 * @internal
 */
#[Small]
final class ConfigurationTest extends TestCase
{
    use ProviderConfigurationTrait;

    /**
     * @var string[]
     */
    private const array IGNORED = [
        'created_at',
        'updated_at',
    ];

    public function testGetProvider(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertNotInstanceOf(DoctrineProvider::class, $configuration->getProvider(), 'provider is null by default.');
    }

    public function testTheTimestampVerifierGetsTheCertificates(): void
    {
        $verifier = $this->createProviderConfiguration([
            'integrity_timestamp_trusted_certificates' => ['/etc/tsa/root.pem'],
            'integrity_timestamp_untrusted_certificates' => ['/etc/tsa/intermediate.pem'],
        ])->getTimestampVerifier();

        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertTrue($verifier->canVerifyAuthorities());
        $this->assertSame(['/etc/tsa/intermediate.pem'], new \ReflectionProperty(TimestampVerifier::class, 'untrustedCertificates')->getValue($verifier));

        $verifier = $this->createProviderConfiguration()->getTimestampVerifier();
        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertFalse($verifier->canVerifyAuthorities(), 'Without trusted certificates, the timestamps are reported as not verified.');
    }

    public function testCompressionIsDisabledByDefault(): void
    {
        $this->assertFalse($this->createProviderConfiguration()->isCompressionEnabled(), '"compression" is disabled by default.');
    }

    public function testCompressionCanBeEnabled(): void
    {
        $this->assertTrue($this->createProviderConfiguration(['compression' => true])->isCompressionEnabled());
    }

    public function testDefaultTablePrefix(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertSame('', $configuration->getTablePrefix(), '"table_prefix" is empty by default.');
    }

    public function testDefaultTableSuffix(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertSame('_audit', $configuration->getTableSuffix(), '"table_suffix" is "_audit" by default.');
    }

    public function testCustomTablePrefix(): void
    {
        $configuration = $this->createProviderConfiguration([
            'table_prefix' => 'audit_',
        ]);

        $this->assertSame('audit_', $configuration->getTablePrefix(), 'Custom "table_prefix" is "audit_".');
    }

    public function testCustomTableSuffix(): void
    {
        $configuration = $this->createProviderConfiguration([
            'table_suffix' => '_audit_log',
        ]);

        $this->assertSame('_audit_log', $configuration->getTableSuffix(), 'Custom "table_suffix" is "_audit_log".');
    }

    public function testIsViewerEnabledByDefault(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertTrue($configuration->isViewerEnabled(), 'Viewer is enabled by default.');
    }

    public function testDisableViewer(): void
    {
        $configuration = $this->createProviderConfiguration();
        $configuration->disableViewer();

        $this->assertFalse($configuration->isViewerEnabled(), 'Viewer is disabled.');
    }

    public function testEnableViewer(): void
    {
        $configuration = $this->createProviderConfiguration();
        $configuration->enableViewer();

        $this->assertTrue($configuration->isViewerEnabled(), 'Viewer is enabled.');
    }

    public function testDefaultViewerPageSize(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertSame(Reader::PAGE_SIZE, $configuration->getViewerPageSize(), \sprintf('Viewer pageSize is %d by default.', Reader::PAGE_SIZE));
    }

    public function testChangeViewerPageSize(): void
    {
        $configuration = $this->createProviderConfiguration();
        $configuration->setViewerPageSize(25);

        $this->assertSame(25, $configuration->getViewerPageSize(), 'Viewer pageSize is 25.');
    }

    public function testViewerPageSizeFromConfig(): void
    {
        $this->assertSame(25, $this->createProviderConfiguration(['viewer' => ['enabled' => true, 'page_size' => 25]])->getViewerPageSize());
        $this->assertSame(1, $this->createProviderConfiguration(['viewer' => ['enabled' => true, 'page_size' => 1]])->getViewerPageSize());
        $this->assertSame(Reader::PAGE_SIZE, $this->createProviderConfiguration(['viewer' => ['enabled' => true, 'page_size' => '25']])->getViewerPageSize(), 'A non-integer page size falls back to the default.');
    }

    #[TestWith([0, Reader::PAGE_SIZE])]
    #[TestWith([-25, 25])]
    #[TestWith([PHP_INT_MIN, Reader::PAGE_SIZE])]
    #[IgnoreDeprecations]
    public function testViewerPageSizeBelowOneIsDeprecated(int $pageSize, int $expected): void
    {
        $this->expectUserDeprecationMessage(\sprintf('Since damienharper/auditor-doctrine-provider 2.1: a viewer page size below 1 is deprecated and will throw an exception in 3.0, %d given (%d used).', $pageSize, $expected));

        $this->assertSame($expected, $this->createProviderConfiguration(['viewer' => ['enabled' => true, 'page_size' => $pageSize]])->getViewerPageSize());
    }

    #[TestWith([0, Reader::PAGE_SIZE])]
    #[TestWith([-10, 10])]
    #[IgnoreDeprecations]
    public function testSetViewerPageSizeBelowOneIsDeprecated(int $pageSize, int $expected): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->expectUserDeprecationMessage(\sprintf('Since damienharper/auditor-doctrine-provider 2.1: a viewer page size below 1 is deprecated and will throw an exception in 3.0, %d given (%d used).', $pageSize, $expected));

        $this->assertSame($expected, $configuration->setViewerPageSize($pageSize)->getViewerPageSize());
    }

    public function testGloballyIgnoredColumns(): void
    {
        $configuration = $this->createProviderConfiguration([
            'ignored_columns' => self::IGNORED,
        ]);

        $this->assertSame(self::IGNORED, $configuration->getIgnoredColumns(), '"ignored_columns" are honored.');
    }

    public function testBatchSizeIsAutoByDefault(): void
    {
        $configuration = $this->createProviderConfiguration();

        $this->assertTrue($configuration->isBatchSizeAuto(), '"batch_size" is "auto" by default.');
        $this->assertSame(Configuration::AUTO_BATCH_SIZE, $configuration->getBatchSize());
    }

    public function testAutoBatchSize(): void
    {
        $configuration = $this->createProviderConfiguration(['batch_size' => 'auto']);

        $this->assertTrue($configuration->isBatchSizeAuto());
        $this->assertSame(500, $configuration->getBatchSize());
    }

    public function testBatchSizeCanBeTurnedOff(): void
    {
        $configuration = $this->createProviderConfiguration(['batch_size' => 0]);

        $this->assertFalse($configuration->isBatchSizeAuto());
        $this->assertSame(0, $configuration->getBatchSize(), 'One INSERT per audit entry.');
    }

    public function testCustomBatchSize(): void
    {
        $configuration = $this->createProviderConfiguration([
            'batch_size' => 500,
        ]);

        $this->assertSame(500, $configuration->getBatchSize(), 'Custom "batch_size" is 500.');
        $this->assertFalse($configuration->isBatchSizeAuto());
    }

    public function testNegativeBatchSizeIsRejected(): void
    {
        $this->expectException(InvalidOptionsException::class);

        $this->createProviderConfiguration([
            'batch_size' => -1,
        ]);
    }

    public function testNonIntegerBatchSizeIsRejected(): void
    {
        $this->expectException(InvalidOptionsException::class);

        $this->createProviderConfiguration([
            'batch_size' => '100',
        ]);
    }

    public function testMaskSecretIsNullByDefault(): void
    {
        $this->assertNull($this->createProviderConfiguration()->getMaskSecret());
    }

    public function testCustomMaskSecret(): void
    {
        $secret = str_repeat('s', 32);

        $this->assertSame($secret, $this->createProviderConfiguration(['mask_secret' => $secret])->getMaskSecret());
    }

    public function testShortMaskSecretIsRejected(): void
    {
        $this->expectException(InvalidOptionsException::class);

        $this->createProviderConfiguration([
            'mask_secret' => str_repeat('s', 31),
        ]);
    }

    public function testMaskSecretLengthIsCountedInBytes(): void
    {
        // 11 characters, 33 bytes
        $secret = str_repeat('€', 11);

        $this->assertSame($secret, $this->createProviderConfiguration(['mask_secret' => $secret])->getMaskSecret());
    }

    public function testGetEntities(): void
    {
        $entities = [
            Post::class => null,
            Comment::class => null,
            AuditedEntity::class => [
                'ignored_columns' => ['ignoredField'],
                'enabled' => true,
                'roles' => null,
            ],
            AuditableButUnauditedEntity::class => [
                'ignored_columns' => ['ignoredField'],
                'enabled' => false,
                'roles' => [
                    Security::VIEW_SCOPE => ['ROLE1', 'ROLE2'],
                ],
            ],
        ];

        $configuration = $this->createProviderConfiguration([
            'entities' => $entities,
        ]);

        $this->assertSame($entities, $configuration->getEntities(), 'AuditConfiguration::getEntities() returns configured entities list.');
    }
}
