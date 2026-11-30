import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Spinner } from '@/components/ui/form';
import { errorText } from '@/shared/errors';
import { apiGet } from '@/lib/api';
import { peopleKeys, type SectionElectives, type StudentProfile, students } from './api';
import { Checkbox, PageHeader, TableFrame, td, th } from './ui';

/**
 * A section's electives (decision 0021): students x the elective subjects
 * taught there. The office and the section's Class Mentor tick who takes
 * what; an elective's teacher then sees only those students.
 */
export function SectionElectivesPage() {
  const { id = '' } = useParams();
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const grid = useQuery({ queryKey: peopleKeys.sectionElectives(id), queryFn: apiGet<SectionElectives>(`/sections/${id}/electives`) });
  // Only the students whose ticks changed are sent: student id => their full new list.
  const [changes, setChanges] = useState<Record<string, string[]>>({});
  const save = useMutation({
    mutationFn: () => students.saveSectionElectives(id, changes),
    onSuccess: (data) => {
      queryClient.setQueryData(peopleKeys.sectionElectives(id), data);
      setChanges({});
      // The students' profiles show their electives.
      void queryClient.invalidateQueries({ queryKey: ['students', 'one'] });
    },
  });

  if (grid.isPending) return <Spinner label={t('common.loading')} />;
  if (grid.isError) return <Alert tone="danger">{errorText(t, grid.error)}</Alert>;

  const data = grid.data;
  const chosen = (studentId: string, saved: string[]) => changes[studentId] ?? saved;
  const toggle = (studentId: string, saved: string[], subjectId: string, on: boolean) => {
    const current = chosen(studentId, saved);
    const next = on ? [...current.filter((s) => s !== subjectId), subjectId] : current.filter((s) => s !== subjectId);
    setChanges({ ...changes, [studentId]: next });
  };
  const dirty = Object.keys(changes).length > 0;

  return (
    <div className="flex flex-col gap-4">
      <Link to={`/students?section=${id}`} className="inline-flex items-center gap-1.5 text-sm text-primary underline-offset-2 hover:underline">
        <ArrowLeft aria-hidden="true" className="size-4 rtl:rotate-180" />
        {t('students.profile.back')}
      </Link>
      <PageHeader title={t('electives.title', { section: data.section.label })} intro={t('electives.intro')} />

      {save.isError ? <Alert tone="danger">{errorText(t, save.error)}</Alert> : null}
      {save.isSuccess && !dirty ? <Alert tone="success">{t('electives.saved')}</Alert> : null}

      {data.subjects.length === 0 ? (
        <Card>{t('electives.noSubjects')}</Card>
      ) : data.students.length === 0 ? (
        <Card>{t('electives.noStudents')}</Card>
      ) : (
        <>
          <TableFrame>
            <thead>
              <tr>
                <th scope="col" className={th}>
                  {t('students.columns.roll')}
                </th>
                <th scope="col" className={th}>
                  {t('students.columns.name')}
                </th>
                {data.subjects.map((s) => (
                  <th key={s.id} scope="col" className={th}>
                    {s.name}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {data.students.map((student) => (
                <tr key={student.id}>
                  <td className={td}>{student.roll_no ?? '—'}</td>
                  <td className={td}>{student.name}</td>
                  {data.subjects.map((s) => (
                    <td key={s.id} className={td}>
                      <Checkbox
                        label={<span className="sr-only">{t('electives.takes', { student: student.name, subject: s.name })}</span>}
                        checked={chosen(student.id, student.electives).includes(s.id)}
                        onChange={(e) => toggle(student.id, student.electives, s.id, e.target.checked)}
                      />
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </TableFrame>
          <div className="flex justify-end">
            <Button disabled={!dirty || save.isPending} onClick={() => save.mutate()}>
              {t('common.save')}
            </Button>
          </div>
        </>
      )}
    </div>
  );
}

/** On the student's profile: the electives they take; the office and the Class Mentor can change them. */
export function StudentElectivesCard({ student }: { student: StudentProfile }) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const electives = student.electives;
  const [picked, setPicked] = useState<string[] | null>(null);
  const save = useMutation({
    mutationFn: (ids: string[]) => students.setElectives(student.id, ids),
    onSuccess: (data) => {
      queryClient.setQueryData<StudentProfile>(peopleKeys.student(student.id), (old) => (old ? { ...old, electives: data } : old));
      setPicked(null);
    },
  });

  if (!electives || electives.offered.length === 0) return null;
  const current = picked ?? electives.chosen;

  return (
    <Card className="mt-4 flex flex-col gap-3">
      <h2 className="text-base font-semibold">{t('electives.profileTitle')}</h2>
      {save.isError ? <Alert tone="danger">{errorText(t, save.error)}</Alert> : null}
      {electives.can_set ? (
        <>
          <div className="flex flex-wrap gap-4">
            {electives.offered.map((s) => (
              <Checkbox
                key={s.id}
                label={s.name}
                checked={current.includes(s.id)}
                onChange={(e) => setPicked(e.target.checked ? [...current.filter((x) => x !== s.id), s.id] : current.filter((x) => x !== s.id))}
              />
            ))}
          </div>
          <div>
            <Button size="sm" disabled={picked === null || save.isPending} onClick={() => save.mutate(current)}>
              {t('common.save')}
            </Button>
          </div>
        </>
      ) : (
        <p className="text-sm">
          {electives.offered
            .filter((s) => electives.chosen.includes(s.id))
            .map((s) => s.name)
            .join(', ') || t('electives.none')}
        </p>
      )}
    </Card>
  );
}
