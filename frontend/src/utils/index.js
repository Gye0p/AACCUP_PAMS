export function getUrgencyClass(daysRemaining) {
  if (daysRemaining < 8) return 'text-danger-text font-medium'
  if (daysRemaining <= 30) return 'text-warn-text'
  return 'text-muted-text'
}

export function getUrgencyLabel(daysRemaining) {
  if (daysRemaining < 0) {
    const days = Math.abs(daysRemaining)
    return `${days} ${days === 1 ? 'day' : 'days'} overdue`
  }
  if (daysRemaining === 0) return 'Due today'
  return `${daysRemaining} ${daysRemaining === 1 ? 'day' : 'days'}`
}

export function formatDeadlineSummary(daysRemaining, status) {
  if (status === 'completed') return 'Completed'
  if (daysRemaining < 0) {
    const days = Math.abs(daysRemaining)
    return `Compliance deadline: ${days} ${days === 1 ? 'day' : 'days'} overdue`
  }
  if (daysRemaining === 0) return 'Compliance deadline: due today'
  return `Compliance deadline: ${daysRemaining} ${daysRemaining === 1 ? 'day' : 'days'}`
}

export function formatDate(dateString) {
  if (!dateString) return 'Not set'
  const date = new Date(dateString)
  if (Number.isNaN(date.getTime())) return 'Not set'
  return date.toLocaleDateString('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  })
}

export function formatDateTime(dateString) {
  if (!dateString) return 'Not recorded'
  const date = new Date(dateString)
  if (Number.isNaN(date.getTime())) return 'Not recorded'
  return date.toLocaleString('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function formatDateShort(dateString) {
  if (!dateString) return ''
  try {
    return new Date(dateString).toISOString().split('T')[0]
  } catch {
    return ''
  }
}

export function formatFileSize(bytes) {
  if (typeof bytes !== 'number' || Number.isNaN(bytes)) return 'Unknown size'
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

export function escapeHtml(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;')
}

export function extractIdFromIri(value) {
  if (!value) return null
  if (typeof value === 'object' && value.id) return value.id
  const text = String(value)
  const segment = text.split('/').pop()
  return segment ? Number(segment) : null
}

export function getAreaLabel(area) {
  if (!area) return 'Accreditation area'
  return area.displayLabel || (area.areaNumber ? `Area ${area.areaNumber}` : area.name || 'Accreditation area')
}

export function getAreaFullOptionLabel(area) {
  if (!area) return 'Accreditation area'
  const label = getAreaLabel(area)
  if (!area.name || label === area.name) return label
  return `${label}: ${area.name}`
}

export function formatProgramTypeDescription(programType) {
  if (programType === 'graduate') {
    return 'Graduate (Mandatory: Area III: Curriculum and Instruction, Area V: Research)'
  }
  if (programType === 'undergraduate') {
    return 'Undergraduate (Mandatory: Area III: Curriculum and Instruction, Area VI: Extension and Community Involvement)'
  }
  return 'Not set'
}

export function getLevelThreeOptionalAreaCodes(programType) {
  return programType === 'graduate'
    ? ['STANDARD_II', 'STANDARD_VI', 'STANDARD_VII', 'LEVEL3_LICENSURE_EXAMINATION', 'LEVEL3_CONSORTIA_LINKAGES']
    : ['STANDARD_II', 'STANDARD_V', 'STANDARD_VII', 'LEVEL3_LICENSURE_EXAMINATION', 'LEVEL3_CONSORTIA_LINKAGES']
}

export function isMandatoryAreaForCycle(area, cycle) {
  if (!area || !cycle) return false
  if (cycle.accreditationLevel === 'Level IV') return true
  if (cycle.accreditationLevel === 'Level III') {
    const mandatoryCodes = cycle.programType === 'graduate'
      ? ['STANDARD_III', 'STANDARD_V']
      : ['STANDARD_III', 'STANDARD_VI']
    return mandatoryCodes.includes(area.code)
  }
  return true
}

export const ROLE_LABELS = {
  ROLE_QUAMC_ADMIN: 'QUAMC Admin',
  ROLE_PRESIDENT: 'President',
  ROLE_CAMPUS_DIRECTOR: 'Campus Director',
  ROLE_VPAA: 'VPAA',
  ROLE_INTERNAL_ACCREDITOR: 'Internal Accreditor',
  ROLE_AREA_COORDINATOR: 'Area Coordinator',
  ROLE_DEAN: 'Dean',
  ROLE_PROGRAM_HEAD: 'Program Head',
}

export const ALL_ROLES = Object.keys(ROLE_LABELS)

export const STATE_LABELS = {
  draft: 'Draft',
  submitted: 'Submitted',
  under_review: 'Under review',
  needs_revision: 'Needs revision',
  approved: 'Approved',
  completed: 'Completed',
}

export const STATE_TEXT_CLASSES = {
  draft: 'text-muted-text',
  submitted: 'text-accent',
  under_review: 'text-warn-text',
  needs_revision: 'text-danger-text font-medium',
  approved: 'text-ok-text',
  completed: 'text-ok-text',
}
