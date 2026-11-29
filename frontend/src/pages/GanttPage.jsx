import { useState } from 'react'
import { useParams, Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { fetchGantt, fetchCycle } from '../api'
import Layout from '../components/Layout'
import GanttChart from '../components/GanttChart'

export default function GanttPage() {
  const { id } = useParams()

  const { data: tasks = [], isLoading: tasksLoading, error: tasksError } = useQuery({
    queryKey: ['gantt', id],
    queryFn: () => fetchGantt(id),
  })

  const { data: cycle } = useQuery({
    queryKey: ['cycle', id],
    queryFn: () => fetchCycle(id),
  })

  // Client-side filters from task metadata
  const [filterCollege, setFilterCollege] = useState('')
  const [filterProgram, setFilterProgram] = useState('')
  const [filterArea, setFilterArea] = useState('')

  const uniqueColleges = [...new Set(tasks.map(t => t.collegeName).filter(Boolean))].sort()
  const uniquePrograms = [...new Set(
    tasks
      .filter(t => !filterCollege || t.collegeName === filterCollege)
      .map(t => t.programName)
      .filter(Boolean)
  )].sort()
  const uniqueAreas = [...new Set(
    tasks
      .filter(t => !filterCollege || t.collegeName === filterCollege)
      .filter(t => !filterProgram || t.programName === filterProgram)
      .map(t => t.areaLabel)
      .filter(Boolean)
  )].sort()

  const filteredTasks = tasks
    .filter(t => !filterCollege || t.collegeName === filterCollege)
    .filter(t => !filterProgram || t.programName === filterProgram)
    .filter(t => !filterArea || t.areaLabel === filterArea)

  function clearAll() {
    setFilterCollege('')
    setFilterProgram('')
    setFilterArea('')
  }
  const anyFilter = filterCollege || filterProgram || filterArea

  const isLoading = tasksLoading
  const error = tasksError

  return (
    <Layout>
      {/* Breadcrumb + header */}
      <div className="flex items-start justify-between gap-4 flex-wrap mb-6">
        <div>
          <nav className="flex items-center gap-2 text-xs text-muted-text mb-2">
            <Link to={`/cycles/${id}`} className="hover:text-ink transition-colors">
              Cycle details
            </Link>
            <svg width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2">
              <path strokeLinecap="round" strokeLinejoin="round" d="M9 18l6-6-6-6" />
            </svg>
            <span>Compliance schedule</span>
          </nav>
          <h1 className="text-lg font-semibold text-ink">Compliance schedule</h1>
          <p className="text-sm text-muted-text mt-1">
            Approved and completed activities for this cycle.
          </p>
        </div>
      </div>

      {/* Filters */}
      {tasks.length > 0 && (
        <div className="flex items-center gap-3 mb-5 flex-wrap">
          {/* College */}
          {uniqueColleges.length > 1 && (
            <>
              <label className="text-xs text-muted-text">College</label>
              <select
                value={filterCollege}
                onChange={e => { setFilterCollege(e.target.value); setFilterProgram(''); setFilterArea('') }}
                className="text-xs border border-border rounded-md bg-panel text-ink px-3 py-1.5 focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15"
              >
                <option value="">All colleges</option>
                {uniqueColleges.map(c => (
                  <option key={c} value={c}>{c}</option>
                ))}
              </select>
            </>
          )}

          {/* Program */}
          {uniquePrograms.length > 1 && (
            <>
              <label className="text-xs text-muted-text">Program</label>
              <select
                value={filterProgram}
                onChange={e => { setFilterProgram(e.target.value); setFilterArea('') }}
                className="text-xs border border-border rounded-md bg-panel text-ink px-3 py-1.5 focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15"
              >
                <option value="">All programs</option>
                {uniquePrograms.map(p => (
                  <option key={p} value={p}>{p}</option>
                ))}
              </select>
            </>
          )}

          {/* Area */}
          {uniqueAreas.length > 1 && (
            <>
              <label className="text-xs text-muted-text">Area</label>
              <select
                value={filterArea}
                onChange={e => setFilterArea(e.target.value)}
                className="text-xs border border-border rounded-md bg-panel text-ink px-3 py-1.5 focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15"
              >
                <option value="">All areas</option>
                {uniqueAreas.map(a => (
                  <option key={a} value={a}>{a}</option>
                ))}
              </select>
            </>
          )}

          {anyFilter && (
            <button
              onClick={clearAll}
              className="text-xs text-muted-text hover:text-ink underline"
            >
              Clear all
            </button>
          )}
        </div>
      )}

      {/* Loading skeleton */}
      {isLoading && (
        <div className="bg-surface border border-border rounded-md p-8">
          <div className="space-y-3 animate-pulse">
            <div className="h-10 bg-border/30 rounded-md" />
            {[1, 2, 3, 4, 5].map(i => <div key={i} className="h-7 bg-border/20 rounded-md" />)}
          </div>
        </div>
      )}

      {/* Error */}
      {error && (
        <div className="flex items-center gap-3 rounded-md border border-danger/30 bg-danger-soft px-5 py-4">
          <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="text-danger-text flex-shrink-0">
            <circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" />
          </svg>
          <span className="text-sm text-danger-text">Failed to load schedule data. Please refresh and try again.</span>
        </div>
      )}

      {/* Empty state */}
      {!isLoading && !error && tasks.length === 0 && (
        <div className="border border-dashed border-border rounded-md px-6 py-16 text-center">
          <div className="flex items-center justify-center w-10 h-10 bg-surface rounded-md mx-auto mb-4">
            <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.5" className="text-muted">
              <path strokeLinecap="round" strokeLinejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
            </svg>
          </div>
          <p className="text-sm font-medium text-ink mb-1">No schedule data</p>
          <p className="text-sm text-muted-text">
            Approved and completed activities will appear in the chart once available.
          </p>
        </div>
      )}

      {/* Gantt chart */}
      {!isLoading && filteredTasks.length > 0 && (
        <>
          {/* Legend */}
          <div className="flex items-center gap-5 mb-3 text-xs text-muted-text">
            <div className="flex items-center gap-1.5">
              <span className="inline-block w-3 h-2.5 rounded-sm bg-accent" />
              Approved
            </div>
            <div className="flex items-center gap-1.5">
              <span className="inline-block w-3 h-2.5 rounded-sm bg-ok" />
              Completed
            </div>
            <div className="flex items-center gap-1.5">
              <span className="inline-block w-3 h-2.5 rounded-sm bg-danger" />
              Overdue
            </div>
          </div>

          <div className="bg-surface border border-border rounded-md overflow-hidden">
            <GanttChart
              tasks={filteredTasks}
              complianceDeadline={cycle?.complianceDeadline}
            />
          </div>
        </>
      )}

      {/* Filtered empty */}
      {!isLoading && tasks.length > 0 && filteredTasks.length === 0 && (
        <p className="text-sm text-muted-text text-center py-8">
          No activities match the current filters.
        </p>
      )}
    </Layout>
  )
}
