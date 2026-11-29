import { useState } from 'react'
import { useParams, useNavigate } from 'react-router-dom'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { fetchAreaAssignment, submitIaReview, updateActivity } from '../api'
import { STATE_LABELS, STATE_TEXT_CLASSES, formatDate, getAreaLabel } from '../utils'
import { useAuth } from '../context/useAuth'
import Layout from '../components/Layout'

export default function IAReviewPage() {
  const { id } = useParams()
  const navigate = useNavigate()
  const { isIA, isAdmin } = useAuth()
  const qc = useQueryClient()

  const { data: aa, isLoading } = useQuery({
    queryKey: ['area-assignment', id],
    queryFn: () => fetchAreaAssignment(id),
  })

  const [iaStatus, setIaStatus] = useState(null)
  const [iaComments, setIaComments] = useState(null)
  const [reviewSuccess, setReviewSuccess] = useState(false)

  const effectiveIaStatus = iaStatus ?? aa?.iaStatus ?? 'pending'
  const effectiveIaComments = iaComments ?? aa?.iaComments ?? ''

  const reviewMutation = useMutation({
    mutationFn: () => submitIaReview(id, { iaStatus: effectiveIaStatus, iaComments: effectiveIaComments }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['area-assignment', id] })
      qc.invalidateQueries({ queryKey: ['cycle'] })
      qc.invalidateQueries({ queryKey: ['dashboard-cycle'] })
      setReviewSuccess(true)
      setTimeout(() => setReviewSuccess(false), 5000)
    }
  })

  const transitionMutation = useMutation({
    mutationFn: ({ actId, transition }) => updateActivity(actId, { transition }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['area-assignment', id] })
  })

  if (isLoading) return (
    <Layout>
      <div className="space-y-4">
        <div className="h-3 w-32 bg-border rounded animate-pulse" />
        <div className="h-5 w-64 bg-border rounded animate-pulse" />
        <div className="mt-6 space-y-3">
          {[1,2].map(i => <div key={i} className="h-20 bg-surface border border-border rounded-md animate-pulse" />)}
        </div>
      </div>
    </Layout>
  )

  const canReview = isIA() || isAdmin()
  const pendingActivities = aa?.complianceActivities?.filter(a =>
    ['submitted', 'under_review'].includes(a.state)
  ) || []
  const areaLabel = getAreaLabel(aa?.area)

  // Per-area completion bar: approved + completed out of total
  const allActivities = aa?.complianceActivities || []
  const doneActivities = allActivities.filter(a =>
    a.state === 'approved' || a.state === 'completed'
  )
  const activityTotal = allActivities.length
  const activityDone  = doneActivities.length
  const activityPct   = activityTotal > 0 ? Math.round((activityDone / activityTotal) * 100) : 0

  return (
    <Layout>
      {/* Back */}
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
        <div className="flex items-center gap-2 mb-1">
          <span className="text-xs font-semibold text-accent">{areaLabel}</span>
          <span className="text-muted-text">&mdash;</span>
          <span className="text-xs text-muted-text">IA review</span>
        </div>
        <h1 className="text-lg font-semibold text-ink">{aa?.area?.name}</h1>

        {/* Per-area activity completion bar */}
        {activityTotal > 0 && (
          <div className="mt-3 flex items-center gap-3">
            <span className="text-xs text-muted-text whitespace-nowrap">
              {activityDone} of {activityTotal} activities approved or completed
            </span>
            <div className="flex-1 max-w-xs h-1.5 bg-border rounded-md overflow-hidden">
              <div
                className="h-full bg-ok rounded-md transition-all"
                style={{ width: `${activityPct}%` }}
              />
            </div>
            <span className="text-xs text-muted-text">{activityPct}%</span>
          </div>
        )}
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-5 gap-6">
        {/* Activities for review */}
        <div className="lg:col-span-3">
          <div className="bg-panel border border-border rounded-md overflow-hidden">
            <div className="px-5 py-4 border-b border-border flex items-center justify-between">
              <h2 className="text-sm font-semibold text-ink">Activities pending review</h2>
              {pendingActivities.length > 0 && (
                <span className="text-xs text-muted-text bg-surface px-2 py-0.5 rounded border border-border">
                  {pendingActivities.length}
                </span>
              )}
            </div>

            {pendingActivities.length === 0 ? (
              <div className="px-5 py-12 text-center">
                <div className="flex items-center justify-center w-10 h-10 bg-surface rounded-md mx-auto mb-3">
                  <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.5" className="text-muted">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
                  </svg>
                </div>
                <p className="text-sm text-muted-text">No activities pending review for this area.</p>
              </div>
            ) : (
              <div className="divide-y divide-border">
                {pendingActivities.map(act => (
                  <ActivityReviewCard
                    key={act.id}
                    activity={act}
                    canReview={canReview}
                    onTransition={(transition) => transitionMutation.mutate({ actId: act.id, transition })}
                    isPending={transitionMutation.isPending}
                  />
                ))}
              </div>
            )}
          </div>
        </div>

        {/* IA Area-level decision */}
        {canReview && (
          <div className="lg:col-span-2">
            <div className="bg-panel border border-border rounded-md p-5">
              <h2 className="text-sm font-semibold text-ink mb-4">Area-level decision</h2>

              {reviewSuccess && (
                <div className="flex items-start gap-2.5 bg-ok/5 border border-ok/20 rounded-md px-3 py-2.5 mb-4">
                  <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-ok">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7"/>
                  </svg>
                  <span className="text-xs text-ok-text">IA review saved.</span>
                </div>
              )}

              <div className="space-y-4">
                <div>
                  <label htmlFor="ia-status" className="block text-xs font-medium text-ink mb-1.5">
                    IA status
                  </label>
                  <select
                    id="ia-status"
                    value={effectiveIaStatus}
                    onChange={e => setIaStatus(e.target.value)}
                    className="form-select"
                  >
                    <option value="pending">Pending</option>
                    <option value="approved">Approved</option>
                    <option value="needs_revision">Needs revision</option>
                  </select>
                </div>

                <div>
                  <label htmlFor="ia-comments" className="block text-xs font-medium text-ink mb-1.5">
                    Comments
                  </label>
                  <textarea
                    id="ia-comments"
                    value={effectiveIaComments}
                    onChange={e => setIaComments(e.target.value)}
                    placeholder="Enter review comments or notes"
                    rows={5}
                    className="form-input resize-y"
                  />
                </div>

                <button
                  onClick={() => reviewMutation.mutate()}
                  disabled={reviewMutation.isPending}
                  className="w-full bg-accent text-panel font-semibold text-sm px-4 py-2 rounded-md hover:opacity-90 transition-opacity disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  {reviewMutation.isPending ? 'Saving…' : 'Save IA review'}
                </button>
              </div>
            </div>
          </div>
        )}
      </div>
    </Layout>
  )
}

function ActivityReviewCard({ activity: act, canReview, onTransition, isPending }) {
  return (
    <div className="px-5 py-4">
      <div className="flex items-start justify-between gap-3 flex-wrap mb-1">
        <div>
          <span className="text-sm font-medium text-ink">{act.title}</span>
          <span className={`inline-block text-xs ml-2 ${STATE_TEXT_CLASSES[act.state] || 'text-muted-text'}`}>
            {STATE_LABELS[act.state]}
          </span>
        </div>
        <span className="text-xs text-muted-text whitespace-nowrap">
          {formatDate(act.startDate)} &mdash; {formatDate(act.endDate)}
        </span>
      </div>

      {act.description && (
        <p className="text-xs text-muted-text mt-1 mb-3 leading-relaxed">{act.description}</p>
      )}

      {canReview && (
        <div className="flex items-center gap-2 mt-3">
          {act.state === 'submitted' && (
            <button
              onClick={() => onTransition('start_review')}
              disabled={isPending}
              className="text-xs font-medium text-accent border border-accent/30 bg-accent/5 hover:bg-accent/10 px-3 py-1.5 rounded-md transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
            >
              Start review
            </button>
          )}
          {act.state === 'under_review' && (
            <>
              <button
                onClick={() => onTransition('approve')}
                disabled={isPending}
                className="text-xs font-medium text-ok-text border border-ok/30 bg-ok/5 hover:bg-ok/10 px-3 py-1.5 rounded-md transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                Approve
              </button>
              <button
                onClick={() => onTransition('request_revision')}
                disabled={isPending}
                className="text-xs font-medium text-danger-text border border-danger/30 bg-danger-soft hover:bg-danger/10 px-3 py-1.5 rounded-md transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                Request revision
              </button>
            </>
          )}
        </div>
      )}
    </div>
  )
}
