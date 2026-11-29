import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import {
  createInternalAccreditorAssignment,
  createCycle,
  deleteInternalAccreditorAssignment,
  fetchCycles,
  fetchInternalAccreditorAssignments,
  fetchAreaAssignments,
  fetchPrograms,
  fetchUsers,
  fetchAreas,
  resetUserPassword,
} from '../api'
import {
  formatDate,
  formatProgramTypeDescription,
  getAreaFullOptionLabel,
  getLevelThreeOptionalAreaCodes,
  STATE_TEXT_CLASSES,
} from '../utils'
import Layout from '../components/Layout'

export default function AdminPage() {
  const qc = useQueryClient()

  const { data: cycles, isLoading: loadingCycles } = useQuery({
    queryKey: ['admin-cycles'],
    queryFn: fetchCycles,
  })

  const { data: programs } = useQuery({
    queryKey: ['programs'],
    queryFn: fetchPrograms,
  })

  const { data: areas = [] } = useQuery({
    queryKey: ['aaccup-areas'],
    queryFn: fetchAreas,
  })

  const [form, setForm] = useState({
    program: '',
    academicYear: '',
    sarReceivedDate: '',
    optionalAreaIds: [],
    optionalAreasChangeReason: '',
  })
  const [formError, setFormError] = useState('')
  const [successMsg, setSuccessMsg] = useState('')

  const createMutation = useMutation({
    mutationFn: createCycle,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-cycles'] })
      setForm({ program: '', academicYear: '', sarReceivedDate: '', optionalAreaIds: [], optionalAreasChangeReason: '' })
      setFormError('')
      setSuccessMsg('Cycle launched. Accreditation areas were generated automatically.')
      setTimeout(() => setSuccessMsg(''), 5000)
    },
    onError: (err) => {
      setFormError(err.response?.data?.detail || 'Failed to create cycle.')
    }
  })

  const selectedProgram = programs?.find(p => p['@id'] === form.program)
  const accreditationLevel = selectedProgram?.accreditationLevel
  const derivedProgramType = selectedProgram?.programType || ''

  const handleSubmit = (e) => {
    e.preventDefault()
    setFormError('')
    if (accreditationLevel === 'Level III' && form.optionalAreaIds.length > 0) {
      if (form.optionalAreaIds.length !== 2) {
        setFormError('Select exactly two optional areas for Level III, or leave them unselected for the Program Head to choose.')
        return
      }
      if (!form.optionalAreasChangeReason.trim()) {
        setFormError('Enter a reason when recording optional areas on the program\'s behalf.')
        return
      }
    }
    const payload = {
      program: form.program,
      academicYear: form.academicYear,
      sarReceivedDate: new Date(form.sarReceivedDate).toISOString(),
      optionalAreaIds: accreditationLevel === 'Level III' && form.optionalAreaIds.length === 2
        ? form.optionalAreaIds
        : null,
    }
    if (accreditationLevel === 'Level III' && form.optionalAreaIds.length === 2) {
      payload.optionalAreasChangeReason = form.optionalAreasChangeReason.trim()
    }
    createMutation.mutate(payload)
  }

  // Optional area codes for Level III
  const level3OptionalCodes = getLevelThreeOptionalAreaCodes(derivedProgramType)
  const optionalAreas = areas.filter(a => level3OptionalCodes.includes(a.code))

  const toggleOptionalArea = (areaId) => {
    setForm(prev => {
      const selected = prev.optionalAreaIds.includes(areaId)
        ? prev.optionalAreaIds.filter(id => id !== areaId)
        : prev.optionalAreaIds.length < 2
          ? [...prev.optionalAreaIds, areaId]
          : prev.optionalAreaIds
      return { ...prev, optionalAreaIds: selected }
    })
  }

  return (
    <Layout>
      <div className="mb-6">
        <h1 className="text-lg font-semibold text-ink">Administration</h1>
        <p className="text-sm text-muted-text mt-1">
          Manage accreditation cycles, programs, and system configuration.
        </p>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Launch cycle form */}
        <div className="lg:col-span-1">
          <div className="bg-panel border border-border rounded-md p-5">
            <h2 className="text-sm font-semibold text-ink mb-4">Launch new cycle</h2>

            {successMsg && (
              <div className="flex items-start gap-2.5 bg-ok/5 border border-ok/20 rounded-md px-3 py-2.5 mb-4">
                <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-ok">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7"/>
                </svg>
                <span className="text-xs text-ok-text">{successMsg}</span>
              </div>
            )}

            {formError && (
              <div className="flex items-start gap-2.5 rounded-md border border-danger/30 bg-danger-soft px-3 py-2.5 mb-4">
                <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-danger-text">
                  <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
                <span className="text-xs text-danger-text">{formError}</span>
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-4">
              <FormField label="Program" required>
                <select
                  value={form.program}
                  onChange={e => setForm(f => ({
                    ...f,
                    program: e.target.value,
                    optionalAreaIds: [],
                    optionalAreasChangeReason: '',
                  }))}
                  required
                  className="form-select"
                >
                  <option value="">Select a program</option>
                  {programs?.map(p => (
                    <option key={p.id} value={p['@id']}>{p.name} ({p.code})</option>
                  ))}
                </select>
              </FormField>

              <FormField label="Accreditation level">
                <div className="form-input text-muted-text">
                  {accreditationLevel || 'Select a program first'}
                </div>
              </FormField>

              {accreditationLevel === 'Level III' && (
                <>
                  <FormField label="Program type">
                    <div className="rounded-md border border-border bg-surface px-3 py-2 text-xs text-ink whitespace-normal break-words">
                      {formatProgramTypeDescription(derivedProgramType)}
                    </div>
                  </FormField>

                  {derivedProgramType && (
                    <div>
                      <div className="flex items-center justify-between gap-2 mb-1.5">
                        <label className="block text-xs font-medium text-ink">
                          Optional areas (optional at launch)
                          <span className="text-muted-text ml-2 font-normal">{form.optionalAreaIds.length}/2 selected</span>
                        </label>
                        {form.optionalAreaIds.length > 0 && (
                          <button
                            type="button"
                            onClick={() => setForm(f => ({ ...f, optionalAreaIds: [], optionalAreasChangeReason: '' }))}
                            className="text-xs text-muted-text hover:text-ink underline"
                          >
                            Clear
                          </button>
                        )}
                      </div>
                      <p className="text-xs text-muted-text mb-2">
                        Leave unselected so the Program Head can choose, or pick 2 areas now on the program&apos;s behalf.
                      </p>
                      <div className="space-y-1.5 max-h-56 overflow-y-auto">
                        {optionalAreas.map(area => (
                          <label
                            key={area.id}
                            className="flex items-start gap-2 text-xs text-ink bg-surface border border-border rounded-md px-3 py-2 cursor-pointer"
                          >
                            <input
                              type="checkbox"
                              checked={form.optionalAreaIds.includes(area.id)}
                              onChange={() => toggleOptionalArea(area.id)}
                              className="mt-0.5 accent-accent"
                            />
                            <span className="whitespace-normal break-words">
                              {getAreaFullOptionLabel(area)}
                            </span>
                          </label>
                        ))}
                      </div>

                      {form.optionalAreaIds.length > 0 && (
                        <div className="mt-3">
                          <label className="block text-xs font-medium text-ink mb-1.5">
                            Reason for recording optional areas <span className="text-danger-text">*</span>
                          </label>
                          <textarea
                            value={form.optionalAreasChangeReason}
                            onChange={e => setForm(f => ({ ...f, optionalAreasChangeReason: e.target.value }))}
                            rows={2}
                            required={form.optionalAreaIds.length === 2}
                            placeholder="Explain why QUAMC Admin is recording optional areas at launch"
                            className="form-input resize-y text-xs"
                          />
                        </div>
                      )}
                    </div>
                  )}
                </>
              )}

              <FormField label="Academic year" required>
                <input
                  value={form.academicYear}
                  onChange={e => setForm(f => ({ ...f, academicYear: e.target.value }))}
                  placeholder="e.g. 2025-2026"
                  required
                  className="form-input"
                />
              </FormField>

              <FormField label="SAR received date" required>
                <input
                  type="date"
                  value={form.sarReceivedDate}
                  onChange={e => setForm(f => ({ ...f, sarReceivedDate: e.target.value }))}
                  required
                  className="form-input"
                />
              </FormField>

              <button
                type="submit"
                disabled={createMutation.isPending}
                className="w-full bg-accent text-panel font-semibold text-sm px-4 py-2.5 rounded-md hover:opacity-90 transition-opacity disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {createMutation.isPending ? (
                  <span className="flex items-center justify-center gap-2">
                    <svg className="animate-spin" width="13" height="13" viewBox="0 0 24 24" fill="none">
                      <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" strokeDasharray="32" strokeDashoffset="8"/>
                    </svg>
                    Launching…
                  </span>
                ) : 'Launch cycle'}
              </button>
            </form>
          </div>

          <InternalAccreditorAssignmentPanel />
        </div>

        {/* Cycles table */}
        <div className="lg:col-span-2">
          <div className="bg-panel border border-border rounded-md overflow-hidden">
            <div className="px-5 py-4 border-b border-border">
              <h2 className="text-sm font-semibold text-ink">All cycles</h2>
            </div>

            {loadingCycles ? (
              <div className="p-5 space-y-3">
                {[1,2,3].map(i => (
                  <div key={i} className="h-10 bg-surface rounded-md animate-pulse" />
                ))}
              </div>
            ) : cycles?.length === 0 ? (
              <div className="px-5 py-12 text-center">
                <p className="text-sm text-muted-text">No cycles created yet.</p>
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b border-border">
                      <Th>ID</Th>
                      <Th>Program</Th>
                      <Th>Academic year</Th>
                      <Th>Compliance deadline</Th>
                      <Th>Status</Th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {cycles?.map(c => (
                      <tr key={c.id} className="hover:bg-surface transition-colors duration-100">
                        <Td className="text-muted-text font-mono text-xs">{c.id}</Td>
                        <Td className="font-medium text-ink">{c.program?.code}</Td>
                        <Td className="text-muted-text">{c.academicYear}</Td>
                        <Td className="text-muted-text">{formatDate(c.complianceDeadline)}</Td>
                        <Td>
                          <span className={`text-xs ${STATE_TEXT_CLASSES[c.status] || 'text-muted-text'}`}>
                            {c.status}
                          </span>
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </div>
      </div>
    </Layout>
  )
}

function InternalAccreditorAssignmentPanel() {
  const qc = useQueryClient()
  const [internalAccreditor, setInternalAccreditor] = useState('')
  const [program, setProgram] = useState('')
  const [areaAssignment, setAreaAssignment] = useState('')
  const [error, setError] = useState('')
  const [resetUser, setResetUser] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [resetMessage, setResetMessage] = useState('')

  const { data: users = [] } = useQuery({ queryKey: ['users'], queryFn: fetchUsers })
  const { data: programs = [] } = useQuery({ queryKey: ['programs'], queryFn: fetchPrograms })
  const { data: areaAssignments = [] } = useQuery({ queryKey: ['area-assignments'], queryFn: fetchAreaAssignments })
  const { data: assignments = [], isLoading } = useQuery({
    queryKey: ['internal-accreditor-assignments'],
    queryFn: fetchInternalAccreditorAssignments,
  })

  const createMutation = useMutation({
    mutationFn: () => createInternalAccreditorAssignment({
      internalAccreditor,
      program,
      areaAssignment,
    }),
    onSuccess: () => {
      setInternalAccreditor('')
      setProgram('')
      setAreaAssignment('')
      setError('')
      qc.invalidateQueries({ queryKey: ['internal-accreditor-assignments'] })
    },
    onError: (err) => setError(err.response?.data?.detail || 'Failed to assign the Internal Accreditor.'),
  })

  const deleteMutation = useMutation({
    mutationFn: (id) => deleteInternalAccreditorAssignment(id),
    onSuccess: () => {
      setError('')
      qc.invalidateQueries({ queryKey: ['internal-accreditor-assignments'] })
    },
    onError: (err) => setError(err.response?.data?.detail || 'Failed to remove the assignment.'),
  })

  const resetPasswordMutation = useMutation({
    mutationFn: () => resetUserPassword(resetUser, newPassword),
    onSuccess: () => {
      setResetUser('')
      setNewPassword('')
      setError('')
      setResetMessage('Password reset successfully.')
    },
    onError: (err) => {
      setResetMessage('')
      setError(err.response?.data?.detail || 'Failed to reset the password.')
    },
  })

  const internalAccreditors = users.filter(u => u.role === 'ROLE_INTERNAL_ACCREDITOR')

  const resolveProgram = (progRef) => {
    if (!progRef) return null
    if (typeof progRef === 'string') {
      return programs.find(p => (p['@id'] || `/api/programs/${p.id}`) === progRef) || null
    }
    return progRef
  }

  const resolveAreaAssignment = (aaRef) => {
    if (!aaRef) return null
    if (typeof aaRef === 'string') {
      return areaAssignments.find(aa => (aa['@id'] || `/api/area_assignments/${aa.id}`) === aaRef) || null
    }
    return aaRef
  }

  const getAreaAssignmentProgram = (aa) => {
    if (!aa?.cycle) return null
    return resolveProgram(aa.cycle.program)
  }

  const areaLabel = (aa) => {
    if (!aa?.area) return 'Unknown area'
    return aa.area.framework === 'LEVEL_IV'
      ? `Outcome area ${aa.area.areaNumber?.replace('IV-', '')}`
      : aa.area.displayLabel || `Area ${aa.area.areaNumber}`
  }

  return (
    <div className="bg-panel border border-border rounded-md p-5 mt-6">
      <h2 className="text-sm font-semibold text-ink mb-1">Assign internal accreditor</h2>
      <p className="text-xs text-muted-text mb-4">
        Assign an IA to a specific accreditation area in a program.
      </p>

      {error && (
        <p className="text-xs text-danger-text mb-3">{error}</p>
      )}

      <form
        className="space-y-3"
        onSubmit={(event) => {
          event.preventDefault()
          createMutation.mutate()
        }}
      >
        <select value={internalAccreditor} onChange={event => setInternalAccreditor(event.target.value)} required className="form-select w-full">
          <option value="">Select internal accreditor</option>
          {internalAccreditors.map(user => (
            <option key={user.id} value={user['@id'] || `/api/users/${user.id}`}>
              {user.fullName || user.email}
            </option>
          ))}
        </select>

        <select
          value={program}
          onChange={event => {
            setProgram(event.target.value)
            setAreaAssignment('')
          }}
          required
          className="form-select w-full"
        >
          <option value="">Select program</option>
          {programs.map(p => (
            <option key={p.id} value={p['@id'] || `/api/programs/${p.id}`}>
              {p.name} ({p.code})
            </option>
          ))}
        </select>

        <select
          value={areaAssignment}
          onChange={event => setAreaAssignment(event.target.value)}
          required
          className="form-select w-full"
        >
          <option value="">Select accreditation area</option>
          {areaAssignments
            .filter(aa => {
              if (!program) return true
              const aaProg = getAreaAssignmentProgram(aa)
              const aaProgIri = aaProg ? (aaProg['@id'] || `/api/programs/${aaProg.id}`) : (typeof aa.cycle?.program === 'string' ? aa.cycle.program : null)
              return aaProgIri === program
            })
            .map(aa => {
              const aaProg = getAreaAssignmentProgram(aa)
              return (
                <option key={aa.id} value={aa['@id'] || `/api/area_assignments/${aa.id}`}>
                  {aaProg?.code || 'Program'} &mdash; {areaLabel(aa)} &mdash; {aa.area?.name}
                </option>
              )
            })}
        </select>

        <button
          type="submit"
          disabled={createMutation.isPending}
          className="w-full bg-accent text-panel font-semibold text-sm px-4 py-2 rounded-md disabled:opacity-50 hover:opacity-90 transition-opacity"
        >
          {createMutation.isPending ? 'Assigning…' : 'Assign area'}
        </button>
      </form>

      {!isLoading && assignments.length > 0 && (
        <div className="mt-4 space-y-2">
          {assignments.map(a => {
            const iaUser = typeof a.internalAccreditor === 'string'
              ? users.find(u => (u['@id'] || `/api/users/${u.id}`) === a.internalAccreditor)
              : a.internalAccreditor
            const iaLabel = iaUser?.fullName || iaUser?.email || (typeof a.internalAccreditor === 'string' ? a.internalAccreditor : 'Assigned IA')
            const assignedArea = resolveAreaAssignment(a.areaAssignment)
            const assignedProgram = resolveProgram(a.program) || getAreaAssignmentProgram(assignedArea)
            const programLabel = assignedProgram?.code || assignedProgram?.name || ''
            const areaText = assignedArea?.area ? areaLabel(assignedArea) : ''
            return (
              <div key={a.id} className="flex items-center justify-between gap-2 text-xs text-muted-text">
                <span>
                  {iaLabel}
                  {programLabel ? ` — ${programLabel}` : ''}
                  {areaText ? ` — ${areaText}` : ''}
                </span>
                <button
                  type="button"
                  onClick={() => deleteMutation.mutate(a.id)}
                  disabled={deleteMutation.isPending}
                  className="text-danger-text hover:underline disabled:opacity-50 flex-shrink-0"
                >
                  Remove
                </button>
              </div>
            )
          })}
        </div>
      )}

      {/* Password reset */}
      <div className="mt-6 border-t border-border pt-5">
        <h3 className="text-sm font-semibold text-ink mb-1">Reset user password</h3>
        <p className="text-xs text-muted-text mb-3">
          Set a new password directly for an authorized user.
        </p>
        {resetMessage && <p className="text-xs text-ok-text mb-3">{resetMessage}</p>}
        <form
          className="space-y-3"
          onSubmit={(event) => {
            event.preventDefault()
            resetPasswordMutation.mutate()
          }}
        >
          <select value={resetUser} onChange={event => setResetUser(event.target.value)} required className="form-select w-full">
            <option value="">Select user</option>
            {users.map(user => (
              <option key={user.id} value={user.id}>{user.fullName || user.email}</option>
            ))}
          </select>
          <input
            type="password"
            value={newPassword}
            onChange={event => setNewPassword(event.target.value)}
            minLength={8}
            required
            placeholder="New password (minimum 8 characters)"
            className="form-input w-full"
          />
          <button
            type="submit"
            disabled={resetPasswordMutation.isPending}
            className="w-full bg-accent text-panel font-semibold text-sm px-4 py-2 rounded-md disabled:opacity-50 hover:opacity-90 transition-opacity"
          >
            {resetPasswordMutation.isPending ? 'Resetting…' : 'Reset password'}
          </button>
        </form>
      </div>
    </div>
  )
}

function FormField({ label, required, children }) {
  return (
    <div>
      <label className="block text-xs font-medium text-ink mb-1.5">
        {label}{required && <span className="text-danger-text ml-0.5">*</span>}
      </label>
      {children}
    </div>
  )
}

function Th({ children }) {
  return (
    <th className="px-4 py-3 text-left text-xs font-medium text-muted-text whitespace-nowrap">
      {children}
    </th>
  )
}

function Td({ children, className = '' }) {
  return (
    <td className={`px-4 py-3 ${className}`}>{children}</td>
  )
}
