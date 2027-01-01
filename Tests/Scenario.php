<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A small, fixed set of time entries, so every test can check reports against numbers that were counted by hand.
 *
 *  #  user  project          activity     begin (Europe/Vienna)  min  rate  cost  billable  exported  tags
 *  1  john  Alpha  (Acme)    Development  2026-01-05 08:00        90   150    60  yes       no        urgent
 *  2  john  Alpha  (Acme)    Meeting      2026-01-05 10:00        20     0    15  no        no        -
 *  3  john  Apollo (Acme)    Development  2026-01-06 09:00        60   100    40  yes       yes       urgent, internal
 *  4  tony  Alpha  (Acme)    Development  2026-01-12 13:00        45    90    30  yes       no        internal
 *  5  tony  Bravo  (Beta)    Meeting      2026-01-20 15:00       120   200    80  yes       yes       -
 *  6  anna  Bravo  (Beta)    Development  2026-02-02 08:30 (*)    30    50    25  yes       no        -
 *  7  anna  Apollo (Acme)    Meeting      2026-02-03 23:30        61     0     0  no        no        urgent
 *  8  john  Alpha  (Acme)    Development  2026-01-07 08:00       still running, never part of a report
 *
 *  (*) recorded in America/New_York
 *
 *  Totals: 426 minutes, revenue 590, costs 250. Acme is billed in EUR, Beta in USD.
 *  Team "Blue": teamlead tony, member john.
 */
final class Scenario
{
    public const TIMEZONE = 'Europe/Vienna';

    public Customer $acme;
    public Customer $beta;
    public Project $alpha;
    public Project $apollo;
    public Project $bravo;
    public Activity $development;
    public Activity $meeting;
    public Tag $urgent;
    public Tag $internal;
    public Team $blue;
    public User $john;
    public User $tony;
    public User $anna;
    public User $susan;
    /** @var array<int, Timesheet> */
    public array $entries = [];
    /** @var array<int, array{0: Timesheet, 1: float, 2: float}> */
    private array $rates = [];

    private function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public static function create(EntityManagerInterface $em): self
    {
        $scenario = new self($em);
        $scenario->load();

        return $scenario;
    }

    private function load(): void
    {
        $users = $this->em->getRepository(User::class);
        foreach (['john' => 'john_user', 'tony' => 'tony_teamlead', 'anna' => 'anna_admin', 'susan' => 'susan_super'] as $property => $username) {
            $user = $users->findOneBy(['username' => $username]);
            if (!($user instanceof User)) {
                throw new \RuntimeException('Missing test user: ' . $username);
            }
            $this->{$property} = $user;
        }
        // one user without alias, he is shown with his username
        $this->john->setAlias('John Doe');
        $this->tony->setAlias(null);
        $this->anna->setAlias('Anna Smith');
        foreach ([$this->john, $this->tony, $this->anna, $this->susan] as $user) {
            // so "today" and the dates on the pages are the same for all of them
            $user->setTimezone(self::TIMEZONE);
            $this->em->persist($user);
        }

        $this->acme = $this->customer('Acme', 'EUR', '#ff0000');
        $this->beta = $this->customer('Beta', 'USD', null);
        $this->alpha = $this->project('Alpha', $this->acme);
        $this->apollo = $this->project('Apollo', $this->acme);
        $this->bravo = $this->project('Bravo', $this->beta);
        $this->development = $this->activity('Development');
        $this->meeting = $this->activity('Meeting');
        $this->urgent = $this->tag('urgent', '#00ff00');
        $this->internal = $this->tag('internal', null);

        $this->blue = new Team('Blue');
        $this->blue->addTeamlead($this->tony);
        $this->blue->addUser($this->john);
        $this->em->persist($this->blue);

        $this->entries[1] = $this->entry($this->john, $this->alpha, $this->development, '2026-01-05 08:00', 90, 150, 60, true, false, [$this->urgent], 'Login form');
        $this->entries[2] = $this->entry($this->john, $this->alpha, $this->meeting, '2026-01-05 10:00', 20, 0, 15, false, false, [], 'Daily');
        $this->entries[3] = $this->entry($this->john, $this->apollo, $this->development, '2026-01-06 09:00', 60, 100, 40, true, true, [$this->urgent, $this->internal], 'Refactoring');
        $this->entries[4] = $this->entry($this->tony, $this->alpha, $this->development, '2026-01-12 13:00', 45, 90, 30, true, false, [$this->internal], 'Review');
        $this->entries[5] = $this->entry($this->tony, $this->bravo, $this->meeting, '2026-01-20 15:00', 120, 200, 80, true, true, [], 'Workshop');
        $this->entries[6] = $this->entry($this->anna, $this->bravo, $this->development, '2026-02-02 08:30', 30, 50, 25, true, false, [], 'Hotfix', 'America/New_York');
        $this->entries[7] = $this->entry($this->anna, $this->apollo, $this->meeting, '2026-02-03 23:30', 61, 0, 0, false, false, [$this->urgent], null);
        $this->entries[8] = $this->entry($this->john, $this->alpha, $this->development, '2026-01-07 08:00', null, 0, 0, true, false, [], 'Still running');

        // custom fields, see CustomFieldSubscriber: "extra charge" yes for 1 and 4, explicitly no for 2, never filled in for the rest
        $this->meta(1, 'extra_charge', '1');
        $this->meta(1, 'ticket', 'ABC-1');
        $this->meta(2, 'extra_charge', '0');
        $this->meta(3, 'extra_charge', '');
        $this->meta(4, 'extra_charge', '1');
        $this->meta(4, 'ticket', 'XYZ-22');
        $this->meta(5, 'ticket', 'ABC-7');
        $this->meta(6, 'ticket', '100%_done');
        $this->meta(7, 'secret', 'ABC-1');

        $this->flush();
    }

    private function meta(int $entry, string $name, string $value): void
    {
        $this->entries[$entry]->setMetaField((new TimesheetMeta())->setName($name)->setValue($value));
    }

    public function customer(string $name, string $currency, ?string $color): Customer
    {
        $customer = new Customer($name);
        $customer->setCountry('AT');
        $customer->setCurrency($currency);
        $customer->setTimezone(self::TIMEZONE);
        $customer->setColor($color);
        $this->em->persist($customer);

        return $customer;
    }

    public function project(string $name, Customer $customer): Project
    {
        $project = new Project();
        $project->setName($name);
        $project->setCustomer($customer);
        $this->em->persist($project);

        return $project;
    }

    public function activity(string $name): Activity
    {
        $activity = new Activity();
        $activity->setName($name);
        $this->em->persist($activity);

        return $activity;
    }

    public function tag(string $name, ?string $color): Tag
    {
        $tag = new Tag();
        $tag->setName($name);
        $tag->setColor($color);
        $this->em->persist($tag);

        return $tag;
    }

    /**
     * @param Tag[] $tags
     * @param int|null $minutes null for an entry that is still running
     */
    public function entry(User $user, Project $project, Activity $activity, string $begin, ?int $minutes, float $rate, float $internalRate, bool $billable, bool $exported, array $tags = [], ?string $description = null, string $timezone = self::TIMEZONE): Timesheet
    {
        $start = new \DateTime($begin, new \DateTimeZone($timezone));

        $entry = new Timesheet();
        $entry->setUser($user);
        $entry->setProject($project);
        $entry->setActivity($activity);
        $entry->setBegin($start);
        if ($minutes !== null) {
            $entry->setEnd((clone $start)->modify('+' . $minutes . ' minutes'));
            $entry->setDuration($minutes * 60);
        }
        $entry->setRate($rate);
        $entry->setInternalRate($internalRate);
        $this->rates[] = [$entry, $rate, $internalRate];
        $entry->setBillable($billable);
        $entry->setExported($exported);
        $entry->setDescription($description);
        foreach ($tags as $tag) {
            $entry->addTag($tag);
        }
        $this->em->persist($entry);

        return $entry;
    }

    /**
     * Kimai calculates the rates of an entry from the hourly rate of its user when it is saved.
     * The scenario needs fixed numbers, so they are written to the database afterwards.
     */
    public function flush(): void
    {
        $this->em->flush();

        foreach ($this->rates as [$entry, $rate, $internalRate]) {
            $this->em->getConnection()->executeStatement(
                'UPDATE kimai2_timesheet SET rate = ?, internal_rate = ? WHERE id = ?',
                [$rate, $internalRate, $entry->getId()]
            );
        }
        $this->rates = [];
    }
}
