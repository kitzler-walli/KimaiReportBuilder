<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Controller;

use App\Controller\AbstractController;
use App\Pdf\HtmlToPdfConverter;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Form\SavedReportForm;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Repository\SavedReportRepository;
use KimaiPlugin\ReportBuilderBundle\Service\ReportBuilder;
use KimaiPlugin\ReportBuilderBundle\Service\ReportExporter;
use KimaiPlugin\ReportBuilderBundle\Service\SettingsMapper;
use KimaiPlugin\ReportBuilderBundle\Voter\SavedReportVoter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/reporting/builder')]
#[IsGranted('view_reporting')]
#[IsGranted('view_custom_report')]
final class ReportController extends AbstractController
{
    public function __construct(
        private readonly SavedReportRepository $repository,
        private readonly SettingsMapper $mapper,
        private readonly ReportBuilder $builder,
    ) {
    }

    #[Route(path: '', name: 'report_builder_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->getUser();
        $reports = $this->repository->findVisibleFor($user, $this->isGranted('manage_custom_report'));

        $rows = [];
        foreach ($reports as $report) {
            $rows[] = [
                'report' => $report,
                'settings' => $this->mapper->fromArray($report->getSettings()),
                'own' => $report->isOwnedBy($user),
                'canEdit' => $this->isGranted(SavedReportVoter::EDIT, $report),
            ];
        }

        return $this->render('@ReportBuilder/index.html.twig', [
            'rows' => $rows,
            'canCreate' => $this->isGranted('create_custom_report'),
        ]);
    }

    #[Route(path: '/create', name: 'report_builder_create', methods: ['GET', 'POST'])]
    #[IsGranted('create_custom_report')]
    public function create(Request $request): Response
    {
        $report = new SavedReport();
        $report->setOwner($this->getUser());

        return $this->edit($report, $request);
    }

    #[Route(path: '/{id}/edit', name: 'report_builder_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editAction(int $id, Request $request): Response
    {
        $report = $this->find($id);
        $this->denyAccessUnlessGranted(SavedReportVoter::EDIT, $report);

        return $this->edit($report, $request);
    }

    private function edit(SavedReport $report, Request $request): Response
    {
        $report->setSettingsModel($this->mapper->fromArray($report->getSettings()));

        $form = $this->createForm(SavedReportForm::class, $report);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $settings = $report->getSettingsModel() ?? new ReportSettings();
            if ($report->getVisibility() !== SavedReport::VISIBILITY_TEAMS) {
                foreach ($report->getTeams()->toArray() as $team) {
                    $report->removeTeam($team);
                }
            }
            $report->setSettings($this->mapper->toArray($settings));

            try {
                $this->repository->save($report);
                $this->flashSuccess('action.update.success');

                return $this->redirectToRoute('report_builder_view', ['id' => $report->getId()]);
            } catch (\Exception $ex) {
                $this->flashUpdateException($ex);
            }
        }

        return $this->render('@ReportBuilder/edit.html.twig', [
            'report' => $report,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/{id}', name: 'report_builder_view', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function view(int $id, Request $request): Response
    {
        $report = $this->find($id);
        $this->denyAccessUnlessGranted(SavedReportVoter::VIEW, $report);

        $settings = $this->mapper->fromArray($report->getSettings());
        [$range, $begin, $end] = $this->readRange($request);
        $offset = $this->readOffset($request);
        $result = $this->buildResult($settings, $request, $range, $begin, $end, $offset);
        $params = $this->rangeParams($range, $begin, $end);

        return $this->render('@ReportBuilder/view.html.twig', [
            'report' => $report,
            'settings' => $settings,
            'result' => $result,
            'chart' => $this->chartData($result, $settings),
            'range' => $range ?? $settings->dateRange,
            'ranges' => ReportSettings::RANGES,
            'range_params' => $offset === 0 ? $params : $params + ['offset' => (string) $offset],
            'step_params' => $params,
            'offset' => $offset,
            'custom_begin' => $begin ?? $settings->begin,
            'custom_end' => $end ?? $settings->end,
            'canEdit' => $this->isGranted(SavedReportVoter::EDIT, $report),
            'canCreate' => $this->isGranted('create_custom_report'),
        ]);
    }

    #[Route(path: '/{id}/export/{format}', name: 'report_builder_export', requirements: ['id' => '\d+', 'format' => 'csv|xlsx|pdf'], methods: ['GET'])]
    public function export(int $id, string $format, Request $request, ReportExporter $exporter, HtmlToPdfConverter $pdfConverter): Response
    {
        $report = $this->find($id);
        $this->denyAccessUnlessGranted(SavedReportVoter::VIEW, $report);

        $settings = $this->mapper->fromArray($report->getSettings());
        [$range, $begin, $end] = $this->readRange($request);
        $result = $this->buildResult($settings, $request, $range, $begin, $end, $this->readOffset($request));

        $name = (string) $report->getName();
        $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
        $filename = trim((string) $filename, '-');
        $filename = ($filename === '' ? 'report' : $filename) . '_' . $result->begin->format('Y-m-d') . '_' . $result->end->format('Y-m-d');

        if ($format === 'pdf') {
            $html = $this->renderView('@ReportBuilder/export.pdf.twig', [
                'report' => $report,
                'result' => $result,
            ]);
            $response = new Response($pdfConverter->convertToPdf($html, ['format' => 'A4-L']));
            $response->headers->set('Content-Type', 'application/pdf');
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename . '.pdf'));

            return $response;
        }

        if ($format === 'xlsx') {
            $file = $exporter->writeXlsx($result, $name);
            $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } else {
            $file = $exporter->writeCsv($result, $request->getLocale());
            $type = 'text/csv';
        }

        $response = new BinaryFileResponse($file);
        $response->headers->set('Content-Type', $type);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename . '.' . $format));
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route(path: '/{id}/duplicate', name: 'report_builder_duplicate', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('create_custom_report')]
    public function duplicate(int $id, Request $request): Response
    {
        $report = $this->find($id);
        $this->denyAccessUnlessGranted(SavedReportVoter::VIEW, $report);

        if (!$this->isCsrfTokenValid('report_builder_action', (string) $request->request->get('_token'))) {
            $this->flashError('action.csrf.error');

            return $this->redirectToRoute('report_builder_index');
        }

        // a copy always starts as a private report of the user who copied it
        $copy = new SavedReport();
        $copy->setOwner($this->getUser());
        $copy->setName(mb_substr($report->getName() . ' (2)', 0, 100));
        $copy->setDescription($report->getDescription());
        $copy->setSettings($report->getSettings());

        try {
            $this->repository->save($copy);
            $this->flashSuccess('action.update.success');

            return $this->redirectToRoute('report_builder_edit', ['id' => $copy->getId()]);
        } catch (\Exception $ex) {
            $this->flashUpdateException($ex);
        }

        return $this->redirectToRoute('report_builder_index');
    }

    #[Route(path: '/{id}/delete', name: 'report_builder_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        $report = $this->find($id);
        $this->denyAccessUnlessGranted(SavedReportVoter::DELETE, $report);

        if (!$this->isCsrfTokenValid('report_builder_action', (string) $request->request->get('_token'))) {
            $this->flashError('action.csrf.error');

            return $this->redirectToRoute('report_builder_index');
        }

        try {
            $this->repository->delete($report);
            $this->flashSuccess('action.delete.success');
        } catch (\Exception $ex) {
            $this->flashDeleteException($ex);
        }

        return $this->redirectToRoute('report_builder_index');
    }

    private function find(int $id): SavedReport
    {
        $report = $this->repository->find($id);
        if (!($report instanceof SavedReport)) {
            throw $this->createNotFoundException('Report not found');
        }

        return $report;
    }

    /**
     * The viewer can look at another period without changing the saved report: ?range=last_month
     * or ?range=custom&begin=2026-01-01&end=2026-01-31
     *
     * @return array{0: ?string, 1: ?\DateTimeImmutable, 2: ?\DateTimeImmutable}
     */
    private function readRange(Request $request): array
    {
        $range = $request->query->get('range');
        if (!\is_string($range) || !\in_array($range, ReportSettings::RANGES, true)) {
            return [null, null, null];
        }

        if ($range !== ReportSettings::RANGE_CUSTOM) {
            return [$range, null, null];
        }

        $begin = $this->readDate($request->query->get('begin'));
        $end = $this->readDate($request->query->get('end'));
        if ($begin === null || $end === null) {
            return [null, null, null];
        }

        return [$range, $begin, $end];
    }

    /**
     * ?offset=-1 shows the period before the selected one, ?offset=1 the one after.
     */
    private function readOffset(Request $request): int
    {
        $offset = $request->query->get('offset');
        if (!\is_string($offset) || preg_match('/^-?\d{1,4}$/', $offset) !== 1) {
            return 0;
        }

        return max(-1200, min(1200, (int) $offset));
    }

    private function readDate(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date;
    }

    /**
     * @return array<string, string>
     */
    private function rangeParams(?string $range, ?\DateTimeImmutable $begin, ?\DateTimeImmutable $end): array
    {
        if ($range === null) {
            return [];
        }

        $params = ['range' => $range];
        if ($range === ReportSettings::RANGE_CUSTOM && $begin !== null && $end !== null) {
            $params['begin'] = $begin->format('Y-m-d');
            $params['end'] = $end->format('Y-m-d');
        }

        return $params;
    }

    private function buildResult(ReportSettings $settings, Request $request, ?string $range, ?\DateTimeImmutable $begin, ?\DateTimeImmutable $end, int $offset = 0): ReportResult
    {
        return $this->builder->build(
            $settings,
            $this->getUser(),
            $this->getDateTimeFactory(),
            $request->getLocale(),
            $range,
            $begin,
            $end,
            $offset
        );
    }

    /**
     * The chart shows the outermost grouping level against the tracked time.
     *
     * @return array{type: string, labels: string[], hours: float[], colors: array<int, ?string>, groupType: string}|null
     */
    private function chartData(ReportResult $result, ReportSettings $settings): ?array
    {
        if ($settings->chart === ReportSettings::CHART_NONE || $result->groups === [] || $result->root->children === []) {
            return null;
        }

        $labels = [];
        $hours = [];
        $colors = [];
        foreach ($result->root->children as $group) {
            $labels[] = $group->label;
            $hours[] = round($group->duration / 3600, 2);
            $colors[] = $group->color;
        }

        return [
            'type' => $settings->chart,
            'labels' => $labels,
            'hours' => $hours,
            'colors' => $colors,
            'groupType' => $result->groups[0],
        ];
    }
}
