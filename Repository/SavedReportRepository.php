<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Repository;

use App\Entity\User;
use Doctrine\ORM\EntityRepository;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;

/**
 * @extends EntityRepository<SavedReport>
 */
class SavedReportRepository extends EntityRepository
{
    public function save(SavedReport $report): void
    {
        $em = $this->getEntityManager();
        $em->persist($report);
        $em->flush();
    }

    public function delete(SavedReport $report): void
    {
        $em = $this->getEntityManager();
        $em->remove($report);
        $em->flush();
    }

    /**
     * All report definitions the user may open: own reports, reports shared with everyone
     * and reports shared with one of the user's teams.
     *
     * @return SavedReport[]
     */
    public function findVisibleFor(User $user, bool $all = false): array
    {
        $qb = $this->createQueryBuilder('r')
            ->select('r', 'o')
            ->join('r.owner', 'o')
            ->orderBy('r.name', 'ASC')
            ->addOrderBy('r.id', 'ASC');

        if (!$all) {
            $or = $qb->expr()->orX(
                'r.owner = :user',
                'r.visibility = :all'
            );
            $qb->setParameter('user', $user);
            $qb->setParameter('all', SavedReport::VISIBILITY_ALL);

            $teamIds = [];
            foreach ($user->getTeams() as $team) {
                $teamIds[] = $team->getId();
            }

            if ($teamIds !== []) {
                $qb->leftJoin('r.teams', 't');
                $or->add($qb->expr()->andX('r.visibility = :teams', $qb->expr()->in('t.id', ':teamIds')));
                $qb->setParameter('teams', SavedReport::VISIBILITY_TEAMS);
                $qb->setParameter('teamIds', $teamIds);
                $qb->distinct();
            }

            $qb->andWhere($or);
        }

        return $qb->getQuery()->getResult();
    }
}
