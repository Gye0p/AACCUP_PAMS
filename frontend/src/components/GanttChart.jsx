import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import FrappeGantt from 'frappe-gantt'
import '../frappe-gantt.css'
import { escapeHtml, formatDate, STATE_LABELS } from '../utils'

export default function GanttChart({ tasks = [], complianceDeadline = null, viewMode = 'Week' }) {
  const containerRef = useRef(null)
  const ganttInstanceRef = useRef(null)
  const navigate = useNavigate()
  const [activeMode, setActiveMode] = useState(viewMode)

  useEffect(() => {
    if (!tasks.length || !containerRef.current) return

    // Clear previous instance
    containerRef.current.innerHTML = ''

    const svgEl = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
    containerRef.current.appendChild(svgEl)

    ganttInstanceRef.current = new FrappeGantt(svgEl, tasks, {
      header_height: 44,
      column_width: 32,
      step: 24,
      bar_height: 20,
      bar_corner_radius: 3,
      arrow_curve: 4,
      padding: 16,
      view_mode: activeMode,
      date_format: 'YYYY-MM-DD',
      readonly: true,
      popup_on: 'hover',
      on_click: (task) => {
        if (task.activityId) navigate(`/activities/${task.activityId}/edit`)
      },
      popup: (ctx) => {
        const t = ctx.task || {}
        const taskState = t.isOverdue
          ? 'Overdue'
          : (STATE_LABELS[t.status || t._state] || t.status || t._state || '')
        ctx.set_title(escapeHtml(t.name || ''))
        ctx.set_subtitle(
          `${escapeHtml(t.areaLabel || '')}` +
          (t.personResponsible ? ` &middot; ${escapeHtml(t.personResponsible)}` : '')
        )
        ctx.set_details(
          `<div style="color:var(--color-muted-text);line-height:1.6">` +
          (t.programName ? `<div>${escapeHtml(t.programName)}</div>` : '') +
          (t.collegeName ? `<div>${escapeHtml(t.collegeName)}</div>` : '') +
          `<div>${formatDate(t.start)} – ${formatDate(t.end)}</div>` +
          (t.evidenceCount != null ? `<div>Evidence files: ${t.evidenceCount}</div>` : '') +
          `<div style="margin-top:3px;color:inherit">${escapeHtml(taskState)}</div>` +
          `</div>`
        )
      },
    })

    // Inject compliance deadline marker after Gantt renders
    if (complianceDeadline) {
      requestAnimationFrame(() => {
        injectDeadlineMarker(containerRef.current, ganttInstanceRef.current, complianceDeadline)
      })
    }

    return () => {
      ganttInstanceRef.current = null
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tasks, complianceDeadline, activeMode])

  const modes = ['Day', 'Week', 'Month']

  return (
    <div>
      {/* View mode switcher */}
      <div className="flex items-center gap-1 px-4 pt-3 pb-1">
        {modes.map(m => (
          <button
            key={m}
            onClick={() => setActiveMode(m)}
            className={`px-2.5 py-1 text-xs rounded-md transition-colors ${
              activeMode === m
                ? 'bg-accent text-panel font-medium'
                : 'text-muted-text hover:text-ink hover:bg-surface'
            }`}
          >
            {m}
          </button>
        ))}
      </div>

      {/* Gantt container */}
      <div className="overflow-x-auto px-2 pb-3" ref={containerRef} />

      {/* Table fallback below Gantt */}
      {tasks.length > 0 && (
        <div className="border-t border-border px-4 py-3">
          <details>
            <summary className="text-xs text-muted-text cursor-pointer hover:text-ink transition-colors">
              View as table
            </summary>
            <div className="mt-3 overflow-x-auto">
              <table className="w-full text-xs">
                <thead>
                  <tr className="border-b border-border">
                    <th className="pb-2 text-left font-medium text-muted-text pr-4">Area</th>
                    <th className="pb-2 text-left font-medium text-muted-text pr-4">Activity</th>
                    <th className="pb-2 text-left font-medium text-muted-text pr-4">Start</th>
                    <th className="pb-2 text-left font-medium text-muted-text pr-4">End</th>
                    <th className="pb-2 text-left font-medium text-muted-text">State</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {tasks.map(t => (
                    <tr key={t.id} className="hover:bg-surface transition-colors">
                      <td className="py-2 pr-4 text-muted-text whitespace-nowrap">{t.areaLabel || '—'}</td>
                      <td className="py-2 pr-4 text-ink">{t.name}</td>
                      <td className="py-2 pr-4 text-muted-text whitespace-nowrap">{formatDate(t.start)}</td>
                      <td className="py-2 pr-4 text-muted-text whitespace-nowrap">{formatDate(t.end)}</td>
                      <td className="py-2 text-muted-text">{t.isOverdue ? 'Overdue' : (STATE_LABELS[t.status || t._state] || t.status || t._state || '—')}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </details>
        </div>
      )}
    </div>
  )
}

function injectDeadlineMarker(container, gantt, deadline) {
  if (!container || !gantt || !deadline) return
  const svgEl = container.querySelector('svg')
  if (!svgEl) return

  try {
    const startDate = gantt.gantt_start
    if (!startDate) return
    const deadlineDate = new Date(deadline)
    const diffDays = Math.round((deadlineDate - startDate) / 86400000)
    if (diffDays < 0) return

    const columnWidth = gantt.options?.column_width || 32
    const headerHeight = gantt.options?.header_height || 44
    const step = gantt.options?.step || 24
    const daysPerColumn = step / 24

    const x = (diffDays / daysPerColumn) * columnWidth
    const svgHeight = svgEl.getAttribute('height') || 400

    const line = document.createElementNS('http://www.w3.org/2000/svg', 'line')
    line.setAttribute('x1', x)
    line.setAttribute('x2', x)
    line.setAttribute('y1', headerHeight)
    line.setAttribute('y2', svgHeight)
    line.setAttribute('class', 'deadline-marker-line')

    const text = document.createElementNS('http://www.w3.org/2000/svg', 'text')
    text.setAttribute('x', x + 3)
    text.setAttribute('y', headerHeight + 12)
    text.setAttribute('class', 'deadline-marker-label')
    text.textContent = 'Deadline'

    svgEl.appendChild(line)
    svgEl.appendChild(text)
  } catch {
    // Non-critical — Gantt internals may not be accessible in all versions
  }
}
