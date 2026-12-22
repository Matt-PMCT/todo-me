<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\AccountLockoutService;
use App\Service\EmailService;
use App\Tests\Unit\UnitTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Twig\Environment;

#[AllowMockObjectsWithoutExpectations]
final class AccountLockoutServiceTest extends UnitTestCase
{
    public function testLocksAndSendsOneEmailAtTheTwentiethFailure(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send');
        $service = $this->createService($mailer);
        $user = $this->createUserWithId();

        for ($i = 0; $i < 19; $i++) {
            $service->recordFailedAttempt($user);
        }
        $this->assertFalse($user->isLocked());

        $service->recordFailedAttempt($user);
        $this->assertTrue($user->isLocked());
    }

    public function testFailuresAreCountedFromTheFirstOneInTheWindow(): void
    {
        $service = $this->createService($this->createMock(MailerInterface::class));
        $user = $this->createUserWithId();
        $user->setFailedLoginAttempts(19);
        $user->setFirstFailedLoginAt(new \DateTimeImmutable('-31 minutes'));

        $service->recordFailedAttempt($user);

        $this->assertSame(1, $user->getFailedLoginAttempts());
        $this->assertFalse($user->isLocked());
    }

    public function testCountRestartsAfterALockExpires(): void
    {
        $service = $this->createService($this->createMock(MailerInterface::class));
        $user = $this->createUserWithId();
        $user->setFailedLoginAttempts(20);
        $user->setFirstFailedLoginAt(new \DateTimeImmutable('-16 minutes'));
        $user->setLockedUntil(new \DateTimeImmutable('-1 minute'));

        $service->recordFailedAttempt($user);

        $this->assertSame(1, $user->getFailedLoginAttempts());
        $this->assertFalse($user->isLocked());
    }

    public function testLockIsSavedWhenTheEmailCannotBeSent(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');
        $user = $this->createUserWithId();
        $user->setFailedLoginAttempts(19);
        $user->setFirstFailedLoginAt(new \DateTimeImmutable());

        $this->createService($mailer, $entityManager)->recordFailedAttempt($user);

        $this->assertTrue($user->isLocked());
    }

    private function createService(MailerInterface $mailer, ?EntityManagerInterface $entityManager = null): AccountLockoutService
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('');

        return new AccountLockoutService(
            $entityManager ?? $this->createStub(EntityManagerInterface::class),
            new EmailService($mailer, $twig, 'http://localhost', 'app@example.com', 'App'),
            new NullLogger(),
        );
    }
}
