import { useEffect, useReducer, useState } from 'react'
import { useNavigate, useSearchParams, useParams } from 'react-router-dom'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { fetchActivity, fetchAreaAssignment, createActivity, updateActivity } from '../api'
import { formatDateShort, getAreaLabel, getUrgencyClass, formatDate } from '../utils'
import Layout from '../components/Layout'
import { useAuth } from '../context/useAuth'

export default function ActivityFormPage() {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [searchParams] = useSearchParams()
  const { id: editId } = useParams()
  const { isAdmin, isProgramHead, isAreaCoordinator } = useAuth()

  const areaAssignmentIri = searchParams.get('areaAssignment') || ''
  const requestedDeadline = searchParams.get('deadline') || ''

  const { data: activity } = useQuery({
    queryKey: ['activity', editId],
    queryFn: () => fetchActivity(editId),
    enabled: !!editId,
  })

  const activityAssignmentIri = typeof activity?.areaAssignment === 'string'
    ? activity.areaAssignment
    : activity?.areaAssignment?.['@id'] || ''
  const effectiveAreaAssignmentIri = areaAssignmentIri || activityAssignmentIri
  const areaAssignmentId = effectiveAreaAssignmentIri.split('/').pop()
  const deadline = requestedDeadline || activity?.areaAssignment?.cycle?.complianceDeadline || ''

  const { data: aa } = useQuery({
    queryKey: ['area-assignment', areaAssignmentId],
    queryFn: () => fetchAreaAssignment(areaAssignmentId),
    enabled: !!areaAssignmentId,
  })

  const [form, dispatchForm] = useReducer((state, action) => {
    if (action.type === 'hydrate') return action.value
    return { ...state, ...action.patch }
  }, {
    title: '',
    description: '',
    startDate: '',
    endDate: '',
  })

  useEffect(() => {
    if (!activity) return
    dispatchForm({
      type: 'hydrate',
      value: {
        title: activity.title || '',
        description: activity.description || '',
        startDate: activity.startDate?.slice(0, 10) || '',
        endDate: activity.endDate?.slice(0, 10) || '',
      },
    })
  }, [activity])

  const [error, setError] = useState('')
  const [reopenReason, setReopenReason] = useState('')
  const [showReopenForm, setShowReopenForm] = useState(false)
  const maxDate = deadline ? formatDateShort(deadline) : ''
  const deadlineDisplay = deadline ? formatDate(deadline) : null
  const deadlineUrgencyClass = deadlineDisplay && activity
    ? getUrgencyClass(activity?.daysRemaining ?? 999)
    : 'text-warn-text'

  const canSubmitForReview = editId && (isAdmin() || isProgramHead() || isAreaCoordinator())
    && (activity?.state === 'draft' || activity?.state === 'needs_revision')
  const canReopen = editId && isAdmin()
    && ['submitted', 'under_review', 'approved', 'completed'].includes(activity?.state)

  const mutation = useMutation({
    mutationFn: (data) => editId
      ? updateActivity(editId, data)
      : createActivity(data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['cycle'] })
      navigate(-1)
    },
    onError: (err) => {
      setError(err.response?.data?.detail || 'Failed to save activity. Please check the form and try again.')
    }
  })

  const handleSubmit = (e) => {
    e.preventDefault()
    setError('')
    const payload = {
      title: form.title,
      description: form.description,
      startDate: form.startDate ? new Date(form.startDate).toISOString() : null,
      endDate: form.endDate ? new Date(form.endDate).toISOString() : null,
    }
    if (!editId) payload.areaAssignment = effectiveAreaAssignmentIri
    mutation.mutate(payload)
  }

  const handleTransition = (transition, extra = {}) => {
    setError('')
    mutation.mutate({ transition, ...extra })
  }

  return (
    <Layout>
      {/* Back button */}
      <button
        onClick={() => navigate(-1)}
        className="flex items-center gap-1.5 text-xs text-muted-text hover:text-ink transition-colors mb-5"
      >
        <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2">
          <path strokeLinecap="round" strokeLinejoin="round" d="M15 19l-7-7 7-7"/>
        </svg>
        Back
      </button>

      <div className="mb-6">
        <h1 className="text-lg font-semibold text-ink">
          {editId ? 'Edit activity' : 'New compliance activity'}
        </h1>
        <p className="text-sm text-muted-text mt-1">
          {editId
            ? 'Update the activity details below.'
            : 'Fill in the details for this compliance activity.'}
        </p>
      </div>

      <div className="max-w-xl">
        {/* Context banner */}
        {aa && (
          <div className="bg-surface border border-border rounded-md px-4 py-3 mb-5">
            <div className="flex items-center gap-3 flex-wrap">
              <span className="text-xs font-semibold text-accent">{getAreaLabel(aa.area)}</span>
              <span className="text-muted-text">&mdash;</span>
              <span className="text-sm text-ink">{aa.area?.name}</span>
              {deadlineDisplay && (
                <span className={`ml-auto text-xs ${deadlineUrgencyClass}`}>
                  Compliance deadline: {deadlineDisplay}
                </span>
              )}
            </div>
          </div>
        )}

        {/* Error */}
        {error && (
          <div className="flex items-start gap-2.5 rounded-md border border-danger/30 bg-danger-soft px-4 py-3 mb-5">
            <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-danger-text">
              <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            <span className="text-sm text-danger-text">{error}</span>
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="act-title" className="block text-xs font-medium text-ink mb-1.5">
              Title <span className="text-danger-text">*</span>
            </label>
            <input
              id="act-title"
              value={form.title}
              onChange={e => dispatchForm({ type: 'patch', patch: { title: e.target.value } })}
              required
              maxLength={300}
              placeholder="Activity title"
              className="w-full border border-border bg-surface rounded-md px-3 py-2 text-sm text-ink placeholder:text-muted-text focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
            />
          </div>

          <div>
            <label htmlFor="act-desc" className="block text-xs font-medium text-ink mb-1.5">
              Description
            </label>
            <textarea
              id="act-desc"
              value={form.description}
              onChange={e => dispatchForm({ type: 'patch', patch: { description: e.target.value } })}
              placeholder="Optional description or notes"
              rows={3}
              className="w-full border border-border bg-surface rounded-md px-3 py-2 text-sm text-ink placeholder:text-muted-text focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15 transition resize-y"
            />
          </div>

          <div className="grid grid-cols-2 gap-4">
            <div>
              <label htmlFor="act-start" className="block text-xs font-medium text-ink mb-1.5">
                Start date <span className="text-danger-text">*</span>
              </label>
              <input
                id="act-start"
                type="date"
                value={form.startDate}
                onChange={e => dispatchForm({ type: 'patch', patch: { startDate: e.target.value } })}
                required
                max={maxDate || undefined}
                className="w-full border border-border bg-surface rounded-md px-3 py-2 text-sm text-ink focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
              />
            </div>
            <div>
              <label htmlFor="act-end" className="block text-xs font-medium text-ink mb-1.5">
                End date <span className="text-danger-text">*</span>
                {maxDate && <span className="text-muted-text font-normal ml-1">(max: {maxDate})</span>}
              </label>
              <input
                id="act-end"
                type="date"
                value={form.endDate}
                onChange={e => dispatchForm({ type: 'patch', patch: { endDate: e.target.value } })}
                required
                max={maxDate || undefined}
                className="w-full border border-border bg-surface rounded-md px-3 py-2 text-sm text-ink focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
              />
            </div>
          </div>

          {/* Actions — only show what current role can do */}
          <div className="flex flex-wrap items-center gap-3 pt-2">
            <button
              type="button"
              onClick={() => navigate(-1)}
              className="text-sm font-medium text-muted-text hover:text-ink border border-border bg-panel hover:bg-surface px-4 py-2 rounded-md transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={mutation.isPending}
              className="bg-accent text-panel font-semibold text-sm px-4 py-2 rounded-md hover:opacity-90 transition-opacity disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {mutation.isPending ? 'Saving…' : (editId ? 'Update activity' : 'Create activity')}
            </button>
            {canSubmitForReview && (
              <button
                type="button"
                onClick={() => handleTransition('submit')}
                disabled={mutation.isPending}
                className="border border-ok/30 bg-ok/5 text-ok-text font-medium text-sm px-4 py-2 rounded-md hover:bg-ok/10 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                Submit for review
              </button>
            )}
            {canReopen && !showReopenForm && (
              <button
                type="button"
                onClick={() => setShowReopenForm(true)}
                disabled={mutation.isPending}
                className="border border-warn/30 bg-warn/5 text-warn-text font-medium text-sm px-4 py-2 rounded-md hover:bg-warn/10 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                Reopen for revision
              </button>
            )}
          </div>

          {canReopen && showReopenForm && (
            <div className="rounded-md border border-warn/30 bg-surface p-4 space-y-2.5">
              <label htmlFor="reopen-reason" className="block text-xs font-medium text-ink">
                Reason for reopening <span className="text-danger-text">*</span>
              </label>
              <textarea
                id="reopen-reason"
                value={reopenReason}
                onChange={e => setReopenReason(e.target.value)}
                placeholder="Describe why this activity needs revision (required)"
                rows={2}
                className="w-full border border-border bg-panel rounded-md px-3 py-2 text-sm text-ink placeholder:text-muted-text focus:outline-none focus:border-warn focus:ring-2 focus:ring-warn/15 transition resize-y"
              />
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => handleTransition('reopen', { reopenReason: reopenReason.trim() })}
                  disabled={!reopenReason.trim() || mutation.isPending}
                  className="border border-warn/30 bg-warn/5 text-warn-text font-medium text-sm px-4 py-2 rounded-md hover:bg-warn/10 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  {mutation.isPending ? 'Reopening…' : 'Confirm reopen'}
                </button>
                <button
                  type="button"
                  onClick={() => { setShowReopenForm(false); setReopenReason('') }}
                  className="text-sm font-medium text-muted-text hover:text-ink border border-border bg-panel hover:bg-surface px-4 py-2 rounded-md transition-colors"
                >
                  Cancel
                </button>
              </div>
            </div>
          )}
        </form>
      </div>
    </Layout>
  )
}
