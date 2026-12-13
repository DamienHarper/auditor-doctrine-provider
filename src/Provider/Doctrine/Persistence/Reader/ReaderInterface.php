<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\AuditStatisticsInterface;

interface ReaderInterface extends AuditReaderInterface, AuditStatisticsInterface {}
