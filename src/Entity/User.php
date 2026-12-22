<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\Index(columns: ['email'], name: 'idx_users_email')]
#[ORM\Index(columns: ['api_token_hash'], name: 'idx_users_api_token_hash')]
#[ORM\Index(columns: ['username'], name: 'idx_users_username')]
#[ORM\HasLifecycleCallbacks]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?string $id = null;

    #[ORM\Column(type: Types::STRING, length: 180, unique: true)]
    private string $email;

    #[ORM\Column(type: Types::STRING, length: 100, unique: true)]
    private string $username;

    #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
    private array $settings = [];

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $emailVerified = false;

    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $emailVerificationToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailVerificationSentAt = null;

    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $passwordResetToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $passwordResetExpiresAt = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $failedLoginAttempts = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lockedUntil = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $firstFailedLoginAt = null;

    /**
     * Raised to end every web session and remember-me cookie at once.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $sessionVersion = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $twoFactorEnabled = false;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $totpSecret = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $backupCodes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $twoFactorEnabledAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $backupCodesGeneratedAt = null;

    #[ORM\Column(type: Types::STRING, name: 'password_hash')]
    private string $passwordHash;

    /**
     * Stores SHA256 hash of the API token (never store plaintext tokens).
     */
    #[ORM\Column(type: Types::STRING, length: 64, unique: true, nullable: true, name: 'api_token_hash')]
    private ?string $apiTokenHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true, name: 'api_token_issued_at')]
    private ?\DateTimeImmutable $apiTokenIssuedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true, name: 'api_token_expires_at')]
    private ?\DateTimeImmutable $apiTokenExpiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at')]
    private \DateTimeImmutable $updatedAt;

    /**
     * @var Collection<int, Project>
     */
    #[ORM\OneToMany(targetEntity: Project::class, mappedBy: 'owner', orphanRemoval: true)]
    private Collection $projects;

    /**
     * @var Collection<int, Task>
     */
    #[ORM\OneToMany(targetEntity: Task::class, mappedBy: 'owner', orphanRemoval: true)]
    private Collection $tasks;

    /**
     * @var Collection<int, Tag>
     */
    #[ORM\OneToMany(targetEntity: Tag::class, mappedBy: 'owner', orphanRemoval: true)]
    private Collection $tags;

    public function __construct()
    {
        $this->projects = new ArrayCollection();
        $this->tasks = new ArrayCollection();
        $this->tags = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * @see UserInterface
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    /**
     * Whether a user stored in a session still matches the database. If not, that session is over.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->email === $this->email
            && $user->passwordHash === $this->passwordHash
            && $user->sessionVersion === $this->sessionVersion;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    /**
     * Ends all web sessions, remember-me cookies and the API login token. Named API tokens keep working.
     */
    public function endAllLogins(): void
    {
        $this->sessionVersion++;
        $this->apiTokenHash = null;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function setPasswordHash(string $passwordHash): static
    {
        $this->passwordHash = $passwordHash;

        return $this;
    }

    public function getApiTokenHash(): ?string
    {
        return $this->apiTokenHash;
    }

    public function setApiTokenHash(?string $apiTokenHash): static
    {
        $this->apiTokenHash = $apiTokenHash;

        // Clear expiration when token is revoked
        if ($apiTokenHash === null) {
            $this->apiTokenIssuedAt = null;
            $this->apiTokenExpiresAt = null;
        }

        return $this;
    }

    public function getApiTokenIssuedAt(): ?\DateTimeImmutable
    {
        return $this->apiTokenIssuedAt;
    }

    public function setApiTokenIssuedAt(?\DateTimeImmutable $apiTokenIssuedAt): static
    {
        $this->apiTokenIssuedAt = $apiTokenIssuedAt;

        return $this;
    }

    public function getApiTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->apiTokenExpiresAt;
    }

    public function setApiTokenExpiresAt(?\DateTimeImmutable $apiTokenExpiresAt): static
    {
        $this->apiTokenExpiresAt = $apiTokenExpiresAt;

        return $this;
    }

    /**
     * Checks if the API token has expired.
     */
    public function isApiTokenExpired(): bool
    {
        if ($this->apiTokenExpiresAt === null) {
            return true; // No expiration set means expired
        }

        return $this->apiTokenExpiresAt < new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @return Collection<int, Project>
     */
    public function getProjects(): Collection
    {
        return $this->projects;
    }

    public function addProject(Project $project): static
    {
        if (!$this->projects->contains($project)) {
            $this->projects->add($project);
            $project->setOwner($this);
        }

        return $this;
    }

    public function removeProject(Project $project): static
    {
        if ($this->projects->removeElement($project)) {
            if ($project->getOwner() === $this) {
                $project->setOwner(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Task>
     */
    public function getTasks(): Collection
    {
        return $this->tasks;
    }

    public function addTask(Task $task): static
    {
        if (!$this->tasks->contains($task)) {
            $this->tasks->add($task);
            $task->setOwner($this);
        }

        return $this;
    }

    public function removeTask(Task $task): static
    {
        if ($this->tasks->removeElement($task)) {
            if ($task->getOwner() === $this) {
                $task->setOwner(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function addTag(Tag $tag): static
    {
        if (!$this->tags->contains($tag)) {
            $this->tags->add($tag);
            $tag->setOwner($this);
        }

        return $this;
    }

    public function removeTag(Tag $tag): static
    {
        if ($this->tags->removeElement($tag)) {
            if ($tag->getOwner() === $this) {
                $tag->setOwner(null);
            }
        }

        return $this;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function setSettings(array $settings): static
    {
        $this->settings = $settings;

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->settings['timezone'] ?? 'UTC';
    }

    public function getDateFormat(): string
    {
        return $this->settings['date_format'] ?? 'MDY';
    }

    public function getStartOfWeek(): int
    {
        return $this->settings['start_of_week'] ?? 0;
    }

    /**
     * Issue #40: Get task spacing preference.
     *
     * @return string 'comfortable' or 'compact'
     */
    public function getTaskSpacing(): string
    {
        return $this->settings['task_spacing'] ?? 'comfortable';
    }

    /**
     * Issue #40: Set task spacing preference.
     */
    public function setTaskSpacing(string $spacing): static
    {
        $this->settings['task_spacing'] = $spacing;

        return $this;
    }

    /**
     * Get the user's default sort preset for the task list.
     */
    public function getDefaultSortPreset(): string
    {
        return $this->settings['default_sort_preset'] ?? 'due_date_priority';
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsWithDefaults(): array
    {
        return array_merge([
            'timezone' => 'UTC',
            'date_format' => 'MDY',
            'start_of_week' => 0,
            'task_spacing' => 'comfortable',
            'theme' => 'system',
            'sync_polling_interval' => 30,
            'default_sort_preset' => 'due_date_priority',
        ], $this->settings);
    }

    /**
     * Get the sync polling interval in seconds.
     *
     * @return int Polling interval (0 = disabled, 10/15/30/60 seconds)
     */
    public function getSyncPollingInterval(): int
    {
        return $this->settings['sync_polling_interval'] ?? 30;
    }

    /**
     * Get the user's theme preference.
     *
     * @return string 'light', 'dark', or 'system'
     */
    public function getTheme(): string
    {
        return $this->settings['theme'] ?? 'system';
    }

    /**
     * Set the user's theme preference.
     */
    public function setTheme(string $theme): static
    {
        $this->settings['theme'] = $theme;

        return $this;
    }

    public function isEmailVerified(): bool
    {
        return $this->emailVerified;
    }

    public function setEmailVerified(bool $emailVerified): static
    {
        $this->emailVerified = $emailVerified;

        return $this;
    }

    public function getEmailVerificationToken(): ?string
    {
        return $this->emailVerificationToken;
    }

    public function setEmailVerificationToken(?string $emailVerificationToken): static
    {
        $this->emailVerificationToken = $emailVerificationToken;

        return $this;
    }

    public function getEmailVerificationSentAt(): ?\DateTimeImmutable
    {
        return $this->emailVerificationSentAt;
    }

    public function setEmailVerificationSentAt(?\DateTimeImmutable $emailVerificationSentAt): static
    {
        $this->emailVerificationSentAt = $emailVerificationSentAt;

        return $this;
    }

    public function getPasswordResetToken(): ?string
    {
        return $this->passwordResetToken;
    }

    public function setPasswordResetToken(?string $passwordResetToken): static
    {
        $this->passwordResetToken = $passwordResetToken;

        return $this;
    }

    public function getPasswordResetExpiresAt(): ?\DateTimeImmutable
    {
        return $this->passwordResetExpiresAt;
    }

    public function setPasswordResetExpiresAt(?\DateTimeImmutable $passwordResetExpiresAt): static
    {
        $this->passwordResetExpiresAt = $passwordResetExpiresAt;

        return $this;
    }

    public function isPasswordResetTokenValid(): bool
    {
        return $this->passwordResetToken !== null
            && $this->passwordResetExpiresAt !== null
            && $this->passwordResetExpiresAt > new \DateTimeImmutable();
    }

    public function getFailedLoginAttempts(): int
    {
        return $this->failedLoginAttempts;
    }

    public function setFailedLoginAttempts(int $failedLoginAttempts): static
    {
        $this->failedLoginAttempts = $failedLoginAttempts;

        return $this;
    }

    public function getLockedUntil(): ?\DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    public function setLockedUntil(?\DateTimeImmutable $lockedUntil): static
    {
        $this->lockedUntil = $lockedUntil;

        return $this;
    }

    public function getFirstFailedLoginAt(): ?\DateTimeImmutable
    {
        return $this->firstFailedLoginAt;
    }

    public function setFirstFailedLoginAt(?\DateTimeImmutable $firstFailedLoginAt): static
    {
        $this->firstFailedLoginAt = $firstFailedLoginAt;

        return $this;
    }

    public function incrementFailedLoginAttempts(): void
    {
        $this->failedLoginAttempts++;
        $this->firstFailedLoginAt ??= new \DateTimeImmutable();
    }

    public function resetFailedLoginAttempts(): void
    {
        $this->failedLoginAttempts = 0;
        $this->firstFailedLoginAt = null;
        $this->lockedUntil = null;
    }

    public function isLocked(): bool
    {
        return $this->lockedUntil !== null && $this->lockedUntil > new \DateTimeImmutable();
    }

    public function getLockoutRemainingSeconds(): int
    {
        if (!$this->isLocked()) {
            return 0;
        }

        return max(0, $this->lockedUntil->getTimestamp() - time());
    }

    public function isTwoFactorEnabled(): bool
    {
        return $this->twoFactorEnabled;
    }

    public function setTwoFactorEnabled(bool $twoFactorEnabled): static
    {
        $this->twoFactorEnabled = $twoFactorEnabled;
        if ($twoFactorEnabled && $this->twoFactorEnabledAt === null) {
            $this->twoFactorEnabledAt = new \DateTimeImmutable();
        }

        return $this;
    }

    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function setTotpSecret(?string $totpSecret): static
    {
        $this->totpSecret = $totpSecret;

        return $this;
    }

    /**
     * @return array<array{hash: string, used: bool}>|null
     */
    public function getBackupCodes(): ?array
    {
        return $this->backupCodes;
    }

    /**
     * @param array<array{hash: string, used: bool}>|null $backupCodes
     */
    public function setBackupCodes(?array $backupCodes): static
    {
        $this->backupCodes = $backupCodes;

        return $this;
    }

    public function getBackupCodesRemaining(): int
    {
        if ($this->backupCodes === null) {
            return 0;
        }

        return count(array_filter($this->backupCodes, fn (array $code) => !$code['used']));
    }

    public function getTwoFactorEnabledAt(): ?\DateTimeImmutable
    {
        return $this->twoFactorEnabledAt;
    }

    public function setTwoFactorEnabledAt(?\DateTimeImmutable $twoFactorEnabledAt): static
    {
        $this->twoFactorEnabledAt = $twoFactorEnabledAt;

        return $this;
    }

    public function getBackupCodesGeneratedAt(): ?\DateTimeImmutable
    {
        return $this->backupCodesGeneratedAt;
    }

    public function setBackupCodesGeneratedAt(?\DateTimeImmutable $backupCodesGeneratedAt): static
    {
        $this->backupCodesGeneratedAt = $backupCodesGeneratedAt;

        return $this;
    }

    /**
     * @see UserInterface
     */
    public function eraseCredentials(): void
    {
        // If you store any temporary, sensitive data on the user, clear it here
    }

    /**
     * Get notification settings from user settings.
     *
     * @return array<string, mixed>
     */
    public function getNotificationSettings(): array
    {
        return array_merge(self::getDefaultNotificationSettings(), $this->settings['notifications'] ?? []);
    }

    /**
     * Set notification settings in user settings.
     *
     * @param array<string, mixed> $notificationSettings
     */
    public function setNotificationSettings(array $notificationSettings): static
    {
        $this->settings['notifications'] = array_merge(
            self::getDefaultNotificationSettings(),
            $notificationSettings
        );

        return $this;
    }

    /**
     * Update specific notification settings without replacing all settings.
     *
     * @param array<string, mixed> $updates
     */
    public function updateNotificationSettings(array $updates): static
    {
        $current = $this->getNotificationSettings();
        $this->settings['notifications'] = array_merge($current, $updates);

        return $this;
    }

    /**
     * Check if a specific notification type is enabled.
     */
    public function isNotificationEnabled(string $type, string $channel = 'email'): bool
    {
        $settings = $this->getNotificationSettings();

        // First check if the channel is enabled
        $channelKey = $channel.'Enabled';
        if (!($settings[$channelKey] ?? false)) {
            return false;
        }

        // Then check if the specific notification type is enabled
        return $settings[$type] ?? false;
    }

    /**
     * Check if current time is within quiet hours (respects user timezone).
     */
    public function isInQuietHours(?\DateTimeImmutable $now = null): bool
    {
        $settings = $this->getNotificationSettings();

        if (!($settings['quietHoursEnabled'] ?? false)) {
            return false;
        }

        $start = $settings['quietHoursStart'] ?? '22:00';
        $end = $settings['quietHoursEnd'] ?? '08:00';

        $timezone = new \DateTimeZone($this->getTimezone());
        $now = ($now ?? new \DateTimeImmutable())->setTimezone($timezone);

        $currentTime = $now->format('H:i');

        // Handle overnight quiet hours (e.g., 22:00 - 08:00)
        if ($start > $end) {
            return $currentTime >= $start || $currentTime < $end;
        }

        // Handle same-day quiet hours (e.g., 13:00 - 14:00)
        return $currentTime >= $start && $currentTime < $end;
    }

    /**
     * Get due soon hours setting for notifications.
     */
    public function getDueSoonHours(): int
    {
        $settings = $this->getNotificationSettings();

        return $settings['dueSoonHours'] ?? 24;
    }

    /**
     * Get the time of day (HH:MM, in the user's timezone) to send the daily summary.
     */
    public function getSummaryTime(): string
    {
        return $this->getNotificationSettings()['summaryTime'];
    }

    /**
     * Get default notification settings.
     *
     * @return array<string, mixed>
     */
    public static function getDefaultNotificationSettings(): array
    {
        return [
            'emailEnabled' => true,
            'pushEnabled' => false,
            'taskDueSoon' => true,
            'taskOverdue' => true,
            'taskDueToday' => true,
            'recurringCreated' => false,
            'quietHoursEnabled' => false,
            'quietHoursStart' => '22:00',
            'quietHoursEnd' => '08:00',
            'dueSoonHours' => 24,
            'summaryTime' => '07:00',
        ];
    }
}
