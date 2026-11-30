<?php

namespace App\Modules\Reports\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Domain\Scopes\ClassScope;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\Electives;
use App\Modules\Reports\Domain\Pdf\OffPdfRenderer;
use App\Modules\Reports\Models\ReportCard;

/**
 * Who sees which report card.
 *
 *  - Staff: whoever makes and publishes cards for the section
 *    (results.publish: Principal, Chief, a Vice Principal's wing), its class
 *    teacher (remarks.edit at class scope), and its subject teachers (their
 *    own subjects only: the other subjects are cut from what they get; an
 *    elective's teacher sees only the cards of students who take it).
 *  - Families (results.view at child or own scope): only published versions
 *    (current or replaced) of their own children's cards (owner's rule 4).
 */
class CardAccess
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly Electives $electives,
    ) {}

    public function staffSeesWhole(User $user, ReportCard|Section $subject): bool
    {
        $probe = $subject instanceof Section ? ReportCards::sectionProbe($subject) : ReportCards::classProbe($subject);

        return $this->access->allows($user, 'results.publish', $probe)
            || $this->access->holdsAt($user, 'results.view', 'school')
            || ($this->access->holdsAt($user, 'remarks.edit', 'class') && app(ClassScope::class)->covers($user, $probe));
    }

    /**
     * The subjects of this section the person teaches (subject scope).
     *
     * @return list<string> subject ids
     */
    public function ownSubjects(User $user, string $sectionId, ?ReportCard $card = null): array
    {
        if (! $this->access->holdsAt($user, 'remarks.edit', 'subject')) {
            return [];
        }
        $out = [];
        foreach ($user->accessScope()['subject_sections'] ?? [] as $key) {
            [$section, $subject] = array_pad(explode(':', (string) $key, 2), 2, '');
            // On a card: an elective only when the student takes it (decision 0021).
            if ($section === $sectionId && $subject !== '' && ($card === null || $this->electives->takes($card->section_id, $card->student_id, $subject))) {
                $out[] = $subject;
            }
        }

        return $out;
    }

    public function mayView(User $user, ReportCard $card): bool
    {
        if ($this->staffSeesWhole($user, $card) || $this->ownSubjects($user, $card->section_id, $card) !== []) {
            return true;
        }

        return $card->isPublic() && $this->access->allows($user, 'results.view', $card);
    }

    /**
     * The signed PDF link: the PDF is the whole card, so only those who see
     * the whole card (staff above, the family for their own child), never a
     * subject teacher, whose view is cut to their own subjects.
     */
    public function mayDownload(User $user, ReportCard $card): bool
    {
        // With PDFs off the button still shows for those who may download, and says why there is no PDF.
        if ($card->pdf === null && ! (OffPdfRenderer::active() && $card->status === ReportCard::PUBLISHED)) {
            return false;
        }
        if ($this->staffSeesWhole($user, $card)) {
            return true;
        }

        return $this->ownSubjects($user, $card->section_id, $card) === []
            && $card->isPublic() && $this->access->allows($user, 'results.view', $card);
    }

    public function mayViewSection(User $user, Section $section): bool
    {
        return $this->staffSeesWhole($user, $section) || $this->ownSubjects($user, (string) $section->getKey()) !== [];
    }

    /**
     * What this person gets of a card.
     *
     * @return array<string, mixed>
     */
    public function present(User $user, ReportCard $card, ReportCards $cards): array
    {
        $whole = $this->staffSeesWhole($user, $card);
        $family = ! $whole && $this->ownSubjects($user, $card->section_id, $card) === [];
        $own = $whole || $family ? null : $this->ownSubjects($user, $card->section_id, $card);
        $snapshot = $card->snapshot;
        if ($own !== null) {
            $snapshot['subjects'] = array_values(array_filter($snapshot['subjects'] ?? [], fn (array $s) => in_array($s['subject_id'], $own, true)));
            unset($snapshot['overall']);
        }
        $remarks = $card->remarks;
        $remarkClass = in_array($card->status, [ReportCard::DRAFT, ReportCard::REVIEWED], true) && $cards->mayRemarkClass($user, $card);
        if ($own !== null) {
            $remarks = ['subjects' => array_intersect_key($remarks['subjects'] ?? [], array_flip($own))];
        }

        return [
            'id' => (string) $card->getKey(),
            'student' => ['id' => $card->student_id, 'name' => $card->student_name],
            'section' => ['id' => $card->section_id, 'label' => $card->section_label],
            'year' => ['id' => $card->year_id, 'name' => $card->year_name],
            'version' => $card->version,
            'status' => $card->status,
            'current' => $card->status !== ReportCard::REPLACED,
            'replaced_by_id' => $card->replaced_by_id,
            'issued_at' => $card->issued_at?->toIso8601String(),
            'snapshot' => $family ? ['overall' => $snapshot['overall'] ?? null] : $snapshot,
            'remarks' => $family ? [] : $remarks,
            'co_scholastic' => $family || $own !== null ? [] : $card->co_scholastic,
            // The areas and grades the Class Mentor chooses from (only for whoever may set them).
            'co_scholastic_options' => $remarkClass ? config('reports.co_scholastic') : null,
            'attendance' => $family || $own !== null ? null : $card->attendance,
            'reissue_reason' => $whole ? $card->reissue_reason : null,
            'has_pdf' => $card->pdf !== null,
            // REPORTS_PDF_DRIVER=off (a demo PC without Docker): no PDFs are made here.
            'pdf_off' => OffPdfRenderer::active(),
            'history' => $whole ? $card->history : [],
            'can' => [
                'remark_class' => $remarkClass,
                'remark_subjects' => in_array($card->status, [ReportCard::DRAFT, ReportCard::REVIEWED], true) ? ($own ?? ($whole ? array_column($snapshot['subjects'] ?? [], 'subject_id') : [])) : [],
                'review' => $card->status === ReportCard::DRAFT && $cards->mayManage($user, Section::query()->findOrFail($card->section_id)),
                'reissue' => $card->status === ReportCard::PUBLISHED && $cards->mayReissue($user),
                'download' => ($card->pdf !== null || (OffPdfRenderer::active() && $card->status === ReportCard::PUBLISHED)) && ($whole || ($family && $card->isPublic())),
            ],
        ];
    }
}
