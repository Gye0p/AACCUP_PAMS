import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { fetchDashboard, fetchGantt, fetchCycle } from '../api'
import { getUrgencyClass, formatDeadlineSummary, formatDate } from '../utils'
import { useAuth } from '../context/useAuth'
import Layout from '../components/Layout'
import GanttChart from '../components/GanttChart'
import { AreaAccordionItem, LevelThreeOptionalAreasPanel } from './CycleDetailPage'

export default function DashboardPage() {
  const { isAdmin, isAreaCoordinator, isProgramHead } = useAuth()
  const showDashboardGantt = isProgramHead()

  const { data: cycles = [], isLoading, error } = useQuery({
    queryKey: ['dashboard'],
    queryFn: fetchDashboard,
  })

  // Default to most urgent active cycle (API returns sorted by daysRemaining asc)
  const [selectedCycleId, setSelectedCycleId] = useState(null)
  const activeCycle = (() => {
    if (!cycles.length) return null
    if (selectedCycleId) return cycles.find(c => c.cycleId === selectedCycleId) || cycles[0]
    return cycles[0]
  })()

  const { data: ganttTasks, isLoading: isGanttLoading, error: ganttError } = useQuery({
    queryKey: ['dashboard-gantt', activeCycle?.cycleId],
    queryFn: () => fetchGantt(activeCycle.cycleId),
    enabled: showDashboardGantt && Boolean(activeCycle?.cycleId),
  })

  const { data: currentCycle } = useQuery({
    queryKey: ['dashboard-cycle', activeCycle?.cycleId],
    queryFn: () => fetchCycle(activeCycle.cycleId),
    enabled: showDashboardGantt && Boolean(activeCycle?.cycleId),
  })

  if (isLoading) return (
    <Layout>
      <PageHeader isProgramHead={showDashboardGantt} />
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-6">
        {[1, 2, 3].map(i => (
          <div key={i} className="bg-surface border border-border rounded-md p-5 animate-pulse">
            <div className="h-3 w-24 bg-border rounded mb-3" />
            <div className="h-4 w-40 bg-border rounded mb-5" />
            <div className="h-3 w-32 bg-border rounded mb-2" />
            <div className="h-3 w-28 bg-border rounded" />
          </div>
        ))}
      </div>
    </Layout>
  )

  if (error) return (
    <Layout>
      <PageHeader isProgramHead={showDashboardGantt} />
      <div className="mt-6 rounded-md border border-danger/30 bg-danger-soft px-5 py-4 flex items-center gap-3">
        <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="text-danger-text flex-shrink-0">
          <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span className="text-sm text-danger-text">Failed to load accreditation cycles. Please refresh and try again.</span>
      </div>
    </Layout>
  )

  return (
    <Layout>
      <div className="flex items-start justify-between gap-4 flex-wrap mb-6">
        <PageHeader isProgramHead={showDashboardGantt} />
        {/* Cycle picker when multiple cycles */}
        {showDashboardGantt && cycles.length > 1 && (
          <select
            value={activeCycle?.cycleId || ''}
            onChange={e => setSelectedCycleId(Number(e.target.value))}
            className="text-sm border border-border rounded-md bg-panel text-ink px-3 py-1.5 focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15"
          >
            {cycles.map(c => (
              <option key={c.cycleId} value={c.cycleId}>
                {c.programCode} — AY {c.academicYear}
              </option>
            ))}
          </select>
        )}
      </div>

      {/* Urgency legend (only 8-30 days and overdue are "loud") */}
      <div className="flex items-center gap-6 mb-5">
        <div className="flex items-center gap-1.5">
          <span className="inline-block w-1.5 h-1.5 rounded-full bg-warn flex-shrink-0" />
          <span className="text-xs text-muted-text">8–30 days</span>
        </div>
        <div className="flex items-center gap-1.5">
          <span className="inline-block w-1.5 h-1.5 rounded-full bg-danger flex-shrink-0" />
          <span className="text-xs text-muted-text">Under 8 days / overdue</span>
        </div>
        <span className="text-xs text-muted-text">30+ days: no indicator</span>
      </div>

      {cycles.length === 0 ? (
        <EmptyState />
      ) : (
        <>
          {showDashboardGantt && activeCycle && (
            <>
              <CycleSummaryBanner cycle={activeCycle} />
              <DashboardSchedule
                cycle={activeCycle}
                tasks={ganttTasks}
                isLoading={isGanttLoading}
                error={ganttError}
              />
              {currentCycle && (
                <DashboardCycleDetails
                  cycle={currentCycle}
                  canAct={isAdmin() || isProgramHead()}
                  canUploadAreaEvidence={isAdmin() || isAreaCoordinator()}
                  canManageSarRecommendations={isAdmin()}
                />
              )}
            </>
          )}
          {!showDashboardGantt && (
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
              {cycles.map(cycle => (
                <CycleCard key={cycle.cycleId} cycle={cycle} />
              ))}
            </div>
          )}
        </>
      )}
    </Layout>
  )
}

function CycleSummaryBanner({ cycle }) {
  const urgencyClass = getUrgencyClass(cycle.daysRemaining)
  return (
    <section className="mb-4 bg-surface border border-border rounded-md px-5 py-4">
      <div className="flex items-center justify-between gap-4 flex-wrap">
        <div>
          <p className="text-xs font-medium text-muted-text uppercase tracking-wider">Current cycle</p>
          <p className="text-base font-semibold text-ink mt-1">
            {cycle.programCode} — AY {cycle.academicYear}
          </p>
          <p className="text-sm text-muted-text mt-0.5">{cycle.programName}</p>
        </div>
        <div>
          <p className="text-xs text-muted-text">Compliance deadline</p>
          <p className="text-sm font-medium text-ink mt-0.5">{formatDate(cycle.deadline)}</p>
          <p className={`text-xs mt-0.5 ${urgencyClass}`}>
            {formatDeadlineSummary(cycle.daysRemaining, cycle.status)}
          </p>
        </div>
      </div>
    </section>
  )
}

function DashboardSchedule({ cycle, tasks, isLoading, error }) {
  return (
    <section className="mb-6 bg-surface border border-border rounded-md overflow-hidden">
      <div className="flex items-center justify-between gap-4 px-5 py-4 border-b border-border">
        <div>
          <h2 className="text-sm font-semibold text-ink">Compliance schedule</h2>
          <p className="text-xs text-muted-text mt-0.5">
            {cycle.programCode} &middot; Approved and completed activities
          </p>
        </div>
        <Link
          to={`/cycles/${cycle.cycleId}`}
          className="flex-shrink-0 text-xs font-medium text-accent hover:underline"
        >
          Open cycle details
        </Link>
      </div>
      {isLoading && (
        <div className="h-40 p-5 animate-pulse">
          <div className="h-full bg-border/30 rounded-md" />
        </div>
      )}
      {error && (
        <div className="px-5 py-6 text-sm text-danger-text">
          Failed to load the compliance schedule.
        </div>
      )}
      {!isLoading && !error && tasks?.length === 0 && (
        <div className="px-5 py-8 text-sm text-muted-text">
          No approved or completed activities yet.
        </div>
      )}
      {!isLoading && !error && tasks?.length > 0 && (
        <GanttChart tasks={tasks} complianceDeadline={cycle.complianceDeadline} />
      )}
    </section>
  )
}

function DashboardCycleDetails({ cycle, canAct, canUploadAreaEvidence, canManageSarRecommendations }) {
  const [openArea, setOpenArea] = useState(null)

  return (
    <section className="mb-6">
      {cycle.accreditationLevel === 'Level III' && (
        <LevelThreeOptionalAreasPanel cycle={cycle} />
      )}
      <div className="flex items-center justify-between gap-4 mb-3">
        <h2 className="text-sm font-medium text-muted-text">
          AACCUP areas ({cycle.areaAssignments?.length || 0} total)
        </h2>
        <Link
          to={`/cycles/${cycle.id}`}
          className="text-xs font-medium text-accent hover:underline"
        >
          Open full cycle page
        </Link>
      </div>
      <div className="space-y-2">
        {cycle.areaAssignments?.map((areaAssignment, index) => (
          <AreaAccordionItem
            key={areaAssignment.id}
            areaAssignment={areaAssignment}
            areaIndex={index}
            cycle={cycle}
            isOpen={openArea === areaAssignment.id}
            onToggle={() => setOpenArea(openArea === areaAssignment.id ? null : areaAssignment.id)}
            cycleDeadline={cycle.complianceDeadline}
            canAct={canAct}
            canEditActivity={canAct}
            canUploadAreaEvidence={canUploadAreaEvidence}
            canManageSarRecommendations={canManageSarRecommendations}
          />
        ))}
      </div>
    </section>
  )
}

function PageHeader({ isProgramHead }) {
  return (
    <div>
      <h1 className="text-lg font-semibold text-ink">
        {isProgramHead ? 'My accreditation cycle' : 'Accreditation cycles'}
      </h1>
      <p className="text-sm text-muted-text mt-1">
        {isProgramHead
          ? 'Your program accreditation cycle and compliance schedule.'
          : 'Active accreditation cycles and their compliance status.'}
      </p>
    </div>
  )
}

function EmptyState() {
  return (
    <div className="border border-dashed border-border rounded-md px-6 py-16 text-center">
      <div className="flex items-center justify-center w-10 h-10 bg-surface rounded-md mx-auto mb-4">
        <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.5" className="text-muted">
          <path strokeLinecap="round" strokeLinejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
        </svg>
      </div>
      <p className="text-sm font-medium text-ink mb-1">No active cycles</p>
      <p className="text-sm text-muted-text">
        Accreditation cycles will appear here once they are launched by an administrator.
      </p>
    </div>
  )
}

function CycleCard({ cycle }) {
  const urgencyClass = getUrgencyClass(cycle.daysRemaining)
  const approvedCount = cycle.approvedAreaCount ?? 0
  const totalCount = cycle.areaCount ?? 0
  const pct = totalCount > 0 ? Math.round((approvedCount / totalCount) * 100) : 0
  const isExpired = cycle.status === 'expired'

  return (
    <Link
      to={`/cycles/${cycle.cycleId}`}
      className="group block bg-panel border border-border rounded-md p-5 hover:border-accent/40 hover:bg-surface transition-colors duration-150"
    >
      {/* Header */}
      <div className="flex items-start justify-between gap-3 mb-3">
        <div className="min-w-0">
          <span className="text-sm font-semibold text-ink leading-none">{cycle.programCode}</span>
          <span className="ml-2 text-xs text-muted-text bg-surface px-1.5 py-0.5 rounded uppercase tracking-wide border border-border">
            {cycle.collegeCode}
          </span>
        </div>
      </div>

      {/* Program name */}
      <p className="text-xs text-muted-text mb-4 leading-snug line-clamp-2">{cycle.programName}</p>

      {cycle.accreditationLevel === 'Level III' && !cycle.optionalAreasSelected && (
        <p className="text-xs text-warn-text mb-3">Optional areas not yet selected</p>
      )}

      {/* Area completion */}
      {totalCount > 0 && (
        <div className="mb-4">
          <div className="flex justify-between items-center mb-1">
            <span className="text-xs text-muted-text">Areas approved</span>
            <span className="text-xs font-medium text-ink">{approvedCount} of {totalCount}</span>
          </div>
          <div className="w-full h-1.5 bg-border rounded-md overflow-hidden">
            <div
              className="h-full bg-ok rounded-md transition-all"
              style={{ width: `${pct}%` }}
            />
          </div>
        </div>
      )}

      {/* Meta */}
      <div className="space-y-1 border-t border-border pt-3">
        <div className="flex justify-between items-center">
          <span className="text-xs text-muted-text">Academic year</span>
          <span className="text-xs font-medium text-ink">AY {cycle.academicYear}</span>
        </div>
        <div className="flex justify-between items-center">
          <span className="text-xs text-muted-text">Compliance deadline</span>
          <span className={`text-xs font-medium ${urgencyClass}`}>{formatDate(cycle.deadline)}</span>
        </div>
        {isExpired && (
          <div className="mt-2 rounded-md bg-danger-soft px-3 py-1.5">
            <span className="text-xs text-danger-text font-medium">Expired</span>
          </div>
        )}
      </div>
    </Link>
  )
}
