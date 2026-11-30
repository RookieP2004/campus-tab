import { useQuery } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Alert, Field, Select } from '@/components/ui/form';
import { allSections, useClasses, useSubjects } from '@/features/academic/api';
import { completeAllocation, isEmptyAllocation } from './allocation';
import { type Allocation, type AllocationPreview, staff } from './api';

/**
 * "Classes and subjects" for a teacher: Class Mentor of one section, and
 * any number of subject-section pairs. The server says, before saving,
 * whom each choice replaces (one teacher per subject in a section) and
 * whether a section or subject is gone. With `exact` and a staff id it
 * also lists what the teacher would stop doing.
 */
export function AllocationFields({
  value,
  onChange,
  staffId,
  exact = false,
  disabled = false,
}: {
  value: Allocation;
  onChange: (next: Allocation) => void;
  staffId?: string;
  exact?: boolean;
  disabled?: boolean;
}) {
  const { t } = useTranslation();
  const classes = useClasses();
  const subjects = useSubjects();
  const sections = allSections(classes.data);
  const done = completeAllocation(value);
  const preview = useQuery({
    queryKey: ['staff', 'allocation-preview', staffId ?? null, exact, done],
    queryFn: () => staff.previewAllocation({ allocation: done, ...(staffId ? { staff_id: staffId } : {}), ...(exact ? { exact: true } : {}) }),
    enabled: !isEmptyAllocation(value) || (exact && Boolean(staffId)),
    retry: false,
  });
  const data: AllocationPreview | undefined = preview.data;
  const sectionLabel = (id: string) => sections.find((s) => s.id === id)?.label ?? '—';
  const subjectName = (id: string) => subjects.data?.find((s) => s.id === id)?.name ?? '—';
  const replacing = (sectionId: string, subjectId: string) =>
    data?.teaching.find((p) => p.section_id === sectionId && p.subject_id === subjectId)?.replaces ?? null;
  const setPair = (index: number, pair: { section_id: string; subject_id: string }) =>
    onChange({ ...value, teaching: value.teaching.map((p, i) => (i === index ? pair : p)) });

  return (
    <div className="flex flex-col gap-3" data-testid="allocation-fields">
      <Field label={t('staff.allocation.mentorOf')}>
        {(p) => (
          <Select
            {...p}
            disabled={disabled}
            value={value.class_mentor_section_id ?? ''}
            onChange={(e) => onChange({ ...value, class_mentor_section_id: e.target.value || null })}
          >
            <option value="">{classes.isPending ? t('common.loading') : t('staff.allocation.noMentor')}</option>
            {sections.map((s) => (
              <option key={s.id} value={s.id}>
                {s.label}
              </option>
            ))}
          </Select>
        )}
      </Field>
      {data?.class_mentor?.replaces && data.class_mentor.section_id === done.class_mentor_section_id ? (
        <ReplacesNotice name={data.class_mentor.replaces.name} />
      ) : null}

      <fieldset className="flex flex-col gap-3">
        <legend className="mb-1 text-sm font-medium">{t('staff.allocation.subjects')}</legend>
        {value.teaching.length === 0 ? <p className="text-sm text-muted">{t('staff.allocation.noSubjects')}</p> : null}
        {value.teaching.map((pair, i) => {
          const replaces = pair.section_id && pair.subject_id ? replacing(pair.section_id, pair.subject_id) : null;
          return (
            <div key={i} className="flex flex-col gap-1.5 rounded-input border border-border p-3">
              <div className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]">
                <Field label={t('staff.allocation.subject', { n: i + 1 })}>
                  {(p) => (
                    <Select {...p} disabled={disabled} value={pair.subject_id} onChange={(e) => setPair(i, { ...pair, subject_id: e.target.value })}>
                      <option value="">{subjects.isPending ? t('common.loading') : t('staff.allocation.chooseSubject')}</option>
                      {(subjects.data ?? []).map((s) => (
                        <option key={s.id} value={s.id}>
                          {s.name}
                        </option>
                      ))}
                    </Select>
                  )}
                </Field>
                <Field label={t('staff.allocation.section', { n: i + 1 })}>
                  {(p) => (
                    <Select {...p} disabled={disabled} value={pair.section_id} onChange={(e) => setPair(i, { ...pair, section_id: e.target.value })}>
                      <option value="">{classes.isPending ? t('common.loading') : t('staff.allocation.chooseSection')}</option>
                      {sections.map((s) => (
                        <option key={s.id} value={s.id}>
                          {s.label}
                        </option>
                      ))}
                    </Select>
                  )}
                </Field>
                <Button
                  type="button"
                  size="sm"
                  variant="ghost"
                  disabled={disabled}
                  aria-label={t('staff.allocation.removePair', { n: i + 1 })}
                  onClick={() => onChange({ ...value, teaching: value.teaching.filter((_, j) => j !== i) })}
                >
                  <Trash2 aria-hidden="true" />
                </Button>
              </div>
              {replaces ? <ReplacesNotice name={replaces.name} /> : null}
            </div>
          );
        })}
        <div>
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={disabled}
            onClick={() => onChange({ ...value, teaching: [...value.teaching, { section_id: '', subject_id: '' }] })}
          >
            <Plus aria-hidden="true" />
            {t('staff.allocation.addPair')}
          </Button>
        </div>
      </fieldset>

      {data && data.problems.length > 0 ? (
        <Alert tone="danger">
          <ul className="flex flex-col gap-1">
            {data.problems.map((p) => (
              <li key={`${p.code}:${p.field}`}>{t(`staff.allocation.problem.${p.code}`, { defaultValue: p.message })}</li>
            ))}
          </ul>
        </Alert>
      ) : null}
      {exact && data && (data.removes.class_mentor_of.length > 0 || data.removes.teaching.length > 0) ? (
        <Alert tone="warning">
          <ul className="flex flex-col gap-1">
            {data.removes.class_mentor_of.map((r) => (
              <li key={r.section_id}>{t('staff.allocation.removesMentor', { section: r.section_label })}</li>
            ))}
            {data.removes.teaching.map((r) => (
              <li key={r.id}>{t('staff.allocation.removesTeaching', { subject: subjectName(r.subject_id), section: sectionLabel(r.section_id) })}</li>
            ))}
          </ul>
        </Alert>
      ) : null}
    </div>
  );
}

function ReplacesNotice({ name }: { name: string | null }) {
  const { t } = useTranslation();
  return (
    <p className="text-sm text-warning" role="status">
      {name ? t('staff.allocation.replaces', { name }) : t('staff.allocation.replacesUnknown')}
    </p>
  );
}
