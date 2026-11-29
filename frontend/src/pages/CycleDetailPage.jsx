import { useState } from 'react'
import { useParams, Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { createSarRecommendation, deleteActivity, downloadReport, fetchCycle, fetchSarRecommendations } from '../api'
import { formatDate, getAreaLabel, isMandatoryAreaForCycle, STATE_LABELS, STATE_TEXT_CLASSES } from '../utils'
import { useAuth } from '../context/useAuth'
import Layout from '../components/Layout'

export default function CycleDetailPage() {
  const { id } = useParams()
  const { isAdmin, isProgramHead, isAreaCoordinator } = useAuth()
  const [openArea, setOpenArea] = useState(null)
  const [reportLoading, setReportLoading] = useState(false)
  const [reportError, setReportError] = useState('')
  const [reportSuccess, setReportSuccess] = useState(null) // { filename, at }

  const { data: cycle, isLoading } = useQuery({
    queryKey: ['cycle', id],
    queryFn: () => fetchCycle(id),
  })

  if (isLoading) return (
    <Layout>
      <div className="space-y-4">
        <div className="h-3 w-32 bg-border rounded animate-pulse" />
        <div className="h-5 w-64 bg-border rounded animate-pulse" />
        <div className="h-3 w-48 bg-border rounded animate-pulse" />
        <div className="mt-6 space-y-2">
          {[1,2,3,4,5].map(i => <div key={i} className="h-12 bg-surface border border-border rounded-md animate-pulse" />)}
        </div>
      </div>
    </Layout>
  )

  const program = cycle?.program
  const deadline = cycle?.complianceDeadline

  const handleReportDownload = async () => {
    setReportLoading(true)
    setReportError('')
    setReportSuccess(null)
    try {
      const filename = await downloadReport(id)
      setReportSuccess({ filename, at: new Date() })
    } catch (error) {
      setReportError(error.response?.data?.detail || 'The report could not be generated.')
    } finally {
      setReportLoading(false)
    }
  }

  const approvedCount = cycle?.areaAssignments?.filter(aa => aa.iaStatus === 'approved').length ?? 0
  const totalCount = cycle?.areaAssignments?.length ?? 0
  const pct = totalCount > 0 ? Math.round((approvedCount / totalCount) * 100) : 0

  return (
    <Layout>
      {/* Breadcrumb */}
      <nav className="flex items-center gap-2 text-xs text-muted-text mb-5">
        <Link to="/dashboard" className="hover:text-ink transition-colors">Dashboard</Link>
        <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2">
          <path strokeLinecap="round" strokeLinejoin="round" d="M9 18l6-6-6-6"/>
        </svg>
        <span>Cycle details</span>
      </nav>

      {/* Header */}
      <div className="flex items-start justify-between gap-4 flex-wrap mb-6">
        <div>
          <h1 className="text-lg font-semibold text-ink leading-tight">{program?.name}</h1>
          <div className="flex items-center gap-3 mt-2 flex-wrap text-xs text-muted-text">
            <span>AY {cycle?.academicYear}</span>
            <span>&middot;</span>
            <span>
              Compliance deadline: <span className="font-medium text-ink">{formatDate(deadline)}</span>
            </span>
            {cycle?.accreditationLevel && (
              <>
                <span>&middot;</span>
                <span className="font-medium text-ink">
                  {cycle.accreditationLevel}
                  {cycle.accreditationLevel === 'Level III' && cycle.programType
                    ? ` — ${cycle.programType}`
                    : ''}
                </span>
              </>
            )}
          </div>
          {/* Area completion summary */}
          {totalCount > 0 && (
            <div className="mt-3 flex items-center gap-3">
              <span className="text-xs text-muted-text">{approvedCount} of {totalCount} areas approved</span>
              <div className="w-32 h-1.5 bg-border rounded-md overflow-hidden">
                <div className="h-full bg-ok rounded-md" style={{ width: `${pct}%` }} />
              </div>
            </div>
          )}
        </div>

        <div className="flex items-center gap-2 flex-shrink-0">
          <button
            type="button"
            onClick={handleReportDownload}
            disabled={reportLoading}
            className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-text hover:text-ink border border-border hover:border-ink/30 bg-panel px-3 py-2 rounded-md transition-all duration-150 disabled:opacity-50"
          >
            {reportLoading ? 'Generating…' : 'Generate report'}
          </button>
          {(isAdmin() || isProgramHead()) && (
            <Link
              to={`/cycles/${id}/gantt`}
              className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-text hover:text-ink border border-border hover:border-ink/30 bg-panel px-3 py-2 rounded-md transition-all duration-150"
            >
              <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75">
                <path strokeLinecap="round" strokeLinejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
              </svg>
              Schedule
            </Link>
          )}
        </div>
      </div>

      {reportError && (
        <div className="mb-5 rounded-md border border-danger/30 bg-danger-soft px-4 py-3 text-sm text-danger-text">
          {reportError}
        </div>
      )}

      {reportSuccess && (
        <div className="mb-5 flex items-start gap-2.5 rounded-md border border-ok/20 bg-ok/5 px-4 py-3">
          <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-ok">
            <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7"/>
          </svg>
          <div>
            <p className="text-sm text-ok-text font-medium">Report saved</p>
            <p className="text-xs text-muted-text mt-0.5">
              {reportSuccess.filename}, downloaded at {reportSuccess.at.toLocaleTimeString()}
            </p>
          </div>
        </div>
      )}

      {/* AACCUP Areas */}
      <div className="mb-3">
        <h2 className="text-sm font-medium text-muted-text">
          AACCUP areas — {cycle?.areaAssignments?.length || 0} total
        </h2>
      </div>

      <div className="space-y-2">
        {cycle?.areaAssignments?.map((aa, index) => (
          <AreaAccordionItem
            key={aa.id}
            areaAssignment={aa}
            areaIndex={index}
            cycle={cycle}
            isOpen={openArea === aa.id}
            onToggle={() => setOpenArea(openArea === aa.id ? null : aa.id)}
            cycleDeadline={deadline}
            canAct={isAdmin() || isProgramHead()}
            canEditActivity={isAdmin() || isProgramHead()}
            canUploadAreaEvidence={isAreaCoordinator() || isAdmin()}
            canManageSarRecommendations={isAdmin()}
          />
        ))}
      </div>
    </Layout>
  )
}

export function AreaAccordionItem({
  areaAssignment, areaIndex: _areaIndex, cycle, isOpen, onToggle,
  cycleDeadline, canAct, canEditActivity, canUploadAreaEvidence,
  canManageSarRecommendations = false,
}) {
  const { isAdmin, isProgramHead, isAreaCoordinator } = useAuth()
  const aa = areaAssignment
  const queryClient = useQueryClient()
  const [deleteError, setDeleteError] = useState('')
  const canUploadActivityEvidence = isAdmin() || isProgramHead() || isAreaCoordinator()
  const isCycleActive = !cycle?.status || cycle.status === 'active'

  const deleteMutation = useMutation({
    mutationFn: deleteActivity,
    onSuccess: () => {
      setDeleteError('')
      queryClient.invalidateQueries({ queryKey: ['cycle'] })
      queryClient.invalidateQueries({ queryKey: ['dashboard-cycle'] })
    },
    onError: (error) => {
      setDeleteError(error.response?.data?.detail || 'The activity could not be deleted.')
    },
  })

  const { data: sarRecommendations = [], isLoading: sarLoading } = useQuery({
    queryKey: ['sar-recommendations', aa.id],
    queryFn: () => fetchSarRecommendations(aa.id),
    enabled: isOpen,
  })

  const [showSarForm, setShowSarForm] = useState(false)
  const [sarText, setSarText] = useState('')
  const [sarType, setSarType] = useState('mandatory')
  const [sarPriority, setSarPriority] = useState('medium')
  const [sarError, setSarError] = useState('')

  const createSarMutation = useMutation({
    mutationFn: createSarRecommendation,
    onSuccess: () => {
      setSarText('')
      setSarType('mandatory')
      setSarPriority('medium')
      setSarError('')
      setShowSarForm(false)
      queryClient.invalidateQueries({ queryKey: ['sar-recommendations', aa.id] })
      queryClient.invalidateQueries({ queryKey: ['cycle'] })
      queryClient.invalidateQueries({ queryKey: ['dashboard-cycle'] })
    },
    onError: (error) => {
      setSarError(error.response?.data?.detail || 'The SAR recommendation could not be added.')
    },
  })

  const handleCreateSar = (event) => {
    event.preventDefault()
    setSarError('')
    if (!sarText.trim()) {
      setSarError('Enter a SAR recommendation.')
      return
    }
    createSarMutation.mutate({
      areaAssignment: aa['@id'] || `/api/area_assignments/${aa.id}`,
      recommendationText: sarText.trim(),
      type: sarType,
      priority: sarPriority,
    })
  }

  const areaLabel = getAreaLabel(aa.area)
  const areaName = aa.area?.name || 'Unnamed accreditation area'
  const isMandatory = isMandatoryAreaForCycle(aa.area, cycle)
  const activityCount = aa.complianceActivities?.length || 0
  const approvedActivities = aa.complianceActivities?.filter(a => a.state === 'approved' || a.state === 'completed').length || 0

  // IA status indicator — no filled pill, just text color
  const iaStatusText = {
    pending: { label: 'Pending', cls: 'text-muted-text' },
    approved: { label: 'Approved', cls: 'text-ok-text' },
    needs_revision: { label: 'Needs revision', cls: 'text-danger-text' },
  }
  const iaDisplay = iaStatusText[aa.iaStatus] || iaStatusText.pending

  return (
    <div className="bg-panel border border-border rounded-md overflow-hidden">
      {/* Accordion header */}
      <button
        onClick={onToggle}
        className="w-full flex items-center justify-between px-5 py-3.5 hover:bg-surface transition-colors duration-100 text-left focus:outline-none focus-visible:ring-1 focus-visible:ring-accent/50"
        aria-expanded={isOpen}
      >
        <div className="flex items-center gap-3 min-w-0 flex-1">
          <span className="flex-shrink-0 text-xs font-semibold text-accent min-w-16">{areaLabel}</span>
          <span className="text-sm text-ink truncate">{areaName}</span>
          {cycle?.accreditationLevel === 'Level III' && (
            <span className="flex-shrink-0 text-xs text-muted-text">
              {isMandatory ? 'Mandatory' : 'Optional'}
            </span>
          )}
          {activityCount > 0 && (
            <span className="flex-shrink-0 text-xs text-muted-text bg-surface px-1.5 py-0.5 rounded border border-border">
              {approvedActivities}/{activityCount}
            </span>
          )}
        </div>
        <div className="flex items-center gap-3 flex-shrink-0 ml-4">
          {/* Area completion bar */}
          {activityCount > 0 && (
            <div className="hidden sm:flex items-center gap-2">
              <div className="w-20 h-1.5 bg-border rounded-md overflow-hidden">
                <div
                  className="h-full bg-ok rounded-md"
                  style={{ width: `${Math.round((approvedActivities / activityCount) * 100)}%` }}
                />
              </div>
            </div>
          )}
          <span className={`text-xs ${iaDisplay.cls}`}>IA: {iaDisplay.label}</span>
          <svg
            width="14" height="14" fill="none" viewBox="0 0 24 24"
            stroke="currentColor" strokeWidth="2" className="text-muted"
            style={{ transform: isOpen ? 'rotate(180deg)' : 'rotate(0deg)', transition: 'transform 200ms' }}
          >
            <path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7"/>
          </svg>
        </div>
      </button>

      {/* Accordion body */}
      {isOpen && (
        <div className="border-t border-border px-5 py-4">
          {aa.iaComments && (
            <div className="flex items-start gap-2.5 bg-warn/5 border border-warn/20 rounded-md px-3 py-2.5 mb-4">
              <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-warn-text">
                <path strokeLinecap="round" strokeLinejoin="round" d="M7 8h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z"/>
              </svg>
              <div>
                <span className="text-xs font-medium text-warn-text block mb-0.5">IA comments</span>
                <p className="text-xs text-ink leading-relaxed">{aa.iaComments}</p>
              </div>
            </div>
          )}

          {/* SAR Recommendations */}
          <div className="mb-4 border border-border rounded-md bg-surface">
            <div className="px-3 py-2.5 border-b border-border flex items-center justify-between gap-3">
              <h3 className="text-xs font-medium text-muted-text uppercase tracking-wide">SAR recommendations</h3>
              {canManageSarRecommendations && (
                <button
                  type="button"
                  onClick={() => setShowSarForm(value => !value)}
                  className="text-xs font-medium text-accent hover:underline"
                >
                  {showSarForm ? 'Cancel' : 'Add recommendation'}
                </button>
              )}
            </div>
            {showSarForm && canManageSarRecommendations && (
              <form onSubmit={handleCreateSar} className="px-3 py-3 border-b border-border space-y-3">
                {sarError && (
                  <div className="rounded-md border border-danger/30 bg-danger-soft px-3 py-2 text-xs text-danger-text">
                    {sarError}
                  </div>
                )}
                <div>
                  <label className="block text-xs font-medium text-ink mb-1.5">Recommendation</label>
                  <textarea
                    value={sarText}
                    onChange={event => setSarText(event.target.value)}
                    rows={3}
                    required
                    className="form-input resize-y"
                    placeholder="Enter the SAR recommendation"
                  />
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block text-xs font-medium text-ink mb-1.5">Type</label>
                    <select value={sarType} onChange={event => setSarType(event.target.value)} className="form-select">
                      <option value="mandatory">Mandatory</option>
                      <option value="enhancement">Enhancement</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-xs font-medium text-ink mb-1.5">Priority</label>
                    <select value={sarPriority} onChange={event => setSarPriority(event.target.value)} className="form-select">
                      <option value="high">High</option>
                      <option value="medium">Medium</option>
                      <option value="low">Low</option>
                    </select>
                  </div>
                </div>
                <button
                  type="submit"
                  disabled={createSarMutation.isPending}
                  className="text-xs font-medium bg-accent text-panel px-3 py-1.5 rounded-md disabled:opacity-50 hover:opacity-90"
                >
                  {createSarMutation.isPending ? 'Adding…' : 'Add recommendation'}
                </button>
              </form>
            )}
            {sarLoading ? (
              <p className="px-3 py-3 text-xs text-muted-text">Loading recommendations…</p>
            ) : sarRecommendations.length === 0 ? (
              <p className="px-3 py-3 text-xs text-muted-text">No SAR recommendations recorded for this area.</p>
            ) : (
              <div className="divide-y divide-border">
                {sarRecommendations.map((rec) => (
                  <div key={rec.id} className="px-3 py-3">
                    <div className="flex items-center gap-2 mb-1">
                      <span className="text-xs font-medium text-ink">{rec.type}</span>
                      <span className="text-xs text-muted-text">{rec.priority} priority</span>
                    </div>
                    <p className="text-xs text-ink leading-relaxed">{rec.recommendationText}</p>
                    {rec.remarks && (
                      <p className="mt-1 text-xs text-muted-text">Remarks: {rec.remarks}</p>
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* Actions */}
          <div className="flex items-center gap-2 mb-4">
            {canAct && (
              <Link
                to={`/activities/new?areaAssignment=${aa['@id']}&deadline=${encodeURIComponent(cycleDeadline)}`}
                className="inline-flex items-center gap-1.5 text-xs font-medium bg-accent text-panel px-3 py-1.5 rounded-md hover:opacity-90 transition-opacity"
              >
                <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2.5">
                  <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                </svg>
                New activity
              </Link>
            )}
            {canUploadAreaEvidence && isCycleActive && (
              <Link
                to={`/evidence/area/${aa.id}`}
                className="inline-flex items-center gap-1.5 text-xs font-medium text-accent border border-accent/30 bg-accent/5 hover:bg-accent/10 px-3 py-1.5 rounded-md transition-colors"
              >
                <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                </svg>
                Upload evidence
              </Link>
            )}
            <Link
              to={`/ia-review/${aa.id}`}
              className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-text hover:text-ink border border-border bg-panel hover:bg-surface px-3 py-1.5 rounded-md transition-colors"
            >
              IA review
            </Link>
          </div>

          {deleteError && (
            <div className="mb-4 rounded-md border border-danger/30 bg-danger-soft px-3 py-2 text-xs text-danger-text">
              {deleteError}
            </div>
          )}

          {/* Activities table */}
          {aa.complianceActivities?.length > 0 ? (
            <div className="border border-border rounded-md overflow-hidden">
              <table className="w-full text-xs">
                <thead>
                  <tr className="border-b border-border">
                    <th className="px-3 py-2.5 text-left font-medium text-muted-text">Activity</th>
                    <th className="px-3 py-2.5 text-left font-medium text-muted-text hidden sm:table-cell">Start</th>
                    <th className="px-3 py-2.5 text-left font-medium text-muted-text hidden sm:table-cell">End</th>
                    <th className="px-3 py-2.5 text-left font-medium text-muted-text">State</th>
                    <th className="px-3 py-2.5 text-left font-medium text-muted-text">Evidence</th>
                    {canEditActivity && <th className="px-3 py-2.5 text-right font-medium text-muted-text">Actions</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {aa.complianceActivities.map(act => (
                    <tr key={act.id} className="hover:bg-surface transition-colors duration-100">
                      <td className="px-3 py-2.5">
                        {canEditActivity ? (
                          <Link
                            to={`/activities/${act.id}/edit`}
                            className="text-ink hover:text-accent transition-colors line-clamp-1"
                          >
                            {act.title}
                          </Link>
                        ) : (
                          <span className="text-ink line-clamp-1">{act.title}</span>
                        )}
                      </td>
                      <td className="px-3 py-2.5 text-muted-text hidden sm:table-cell whitespace-nowrap">
                        {formatDate(act.startDate)}
                      </td>
                      <td className="px-3 py-2.5 text-muted-text hidden sm:table-cell whitespace-nowrap">
                        {formatDate(act.endDate)}
                      </td>
                      <td className="px-3 py-2.5">
                        <span className={`text-xs ${STATE_TEXT_CLASSES[act.state] || 'text-muted-text'}`}>
                          {STATE_LABELS[act.state] || act.state}
                        </span>
                      </td>
                      <td className="px-3 py-2.5">
                        {canUploadActivityEvidence && (act.state === 'draft' || act.state === 'needs_revision') && (
                          <Link
                            to={`/evidence/activity/${act.id}`}
                            className="text-xs text-muted-text hover:text-accent transition-colors inline-flex items-center gap-1"
                          >
                            <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75">
                              <path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                            </svg>
                            Upload
                          </Link>
                        )}
                      </td>
                      {canEditActivity && (
                        <td className="px-3 py-2.5 text-right">
                          {(act.state === 'draft' || act.state === 'needs_revision') && (
                            <button
                              type="button"
                              onClick={() => {
                                if (deleteMutation.isPending) return
                                if (window.confirm(`Delete "${act.title}"? This cannot be undone.`)) {
                                  deleteMutation.mutate(act.id)
                                }
                              }}
                              disabled={deleteMutation.isPending}
                              className="text-xs text-danger-text hover:underline disabled:opacity-50"
                            >
                              Delete
                            </button>
                          )}
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <div className="border border-dashed border-border rounded-md px-4 py-6 text-center">
              <p className="text-xs text-muted-text">No activities yet. Use &ldquo;New activity&rdquo; to add one.</p>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
