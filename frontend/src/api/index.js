import axios from 'axios'

const api = axios.create({
  baseURL: '/api',
  headers: { 'Content-Type': 'application/ld+json' },
})

const fetchCollection = async (path) => {
  const members = []
  let next = path

  while (next) {
    const requestPath = next.startsWith('/api/')
      ? next.slice(4)
      : next
    const response = await api.get(requestPath)
    const data = response.data
    members.push(...(data['hydra:member'] || data.member || []))
    next = data['hydra:view']?.next || data.view?.next || null
  }

  return members
}

const triggerBlobDownload = (blob, filename) => {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
}

const extractDispositionFilename = (headerValue, fallback) => {
  if (!headerValue) return fallback
  const match = /filename="?([^";]+)"?/i.exec(headerValue)
  return match?.[1] || fallback
}

// Attach JWT token to every request
api.interceptors.request.use((config) => {
  const token = localStorage.getItem('jwt_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

// Auto-logout on 401
api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      localStorage.removeItem('jwt_token')
      localStorage.removeItem('jwt_user')
      window.location.href = '/login'
    }
    return Promise.reject(error)
  }
)

// Auth
export const login = (email, password) =>
  axios.post('/api/auth/login', { email, password }, { headers: { 'Content-Type': 'application/json' } })

export const fetchMe = () => api.get('/me').then(r => r.data)

// Dashboard
export const fetchDashboard = () => api.get('/dashboard').then(r => r.data)

// Colleges and Programs
export const fetchColleges = () => fetchCollection('/colleges')
export const fetchPrograms = () => fetchCollection('/programs')
export const fetchAreas = () => fetchCollection('/aaccup_areas')

// Accreditation Cycles
export const fetchCycles = () => fetchCollection('/accreditation_cycles')
export const fetchCycle = (id) => api.get(`/accreditation_cycles/${id}`).then(r => r.data)
export const createCycle = (data) => api.post('/accreditation_cycles', data)
export const updateCycle = (id, data) =>
  api.patch(`/accreditation_cycles/${id}`, data, { headers: { 'Content-Type': 'application/merge-patch+json' } })

// Area Assignments
export const fetchAreaAssignment = (id) => api.get(`/area_assignments/${id}`).then(r => r.data)
export const fetchAreaAssignments = () => fetchCollection('/area_assignments')
export const submitIaReview = (id, data) =>
  api.patch(`/area-assignments/${id}/ia-review`, data, { headers: { 'Content-Type': 'application/merge-patch+json' } })

// Compliance Activities
export const fetchActivities = (areaAssignmentId) =>
  fetchCollection(`/compliance_activities?areaAssignment=${areaAssignmentId}`)
export const fetchActivity = (id) => api.get(`/compliance_activities/${id}`).then(r => r.data)
export const createActivity = (data) => api.post('/compliance_activities', data)
export const updateActivity = (id, data) =>
  api.patch(`/compliance_activities/${id}`, data, { headers: { 'Content-Type': 'application/merge-patch+json' } })
export const deleteActivity = (id) => api.delete(`/compliance_activities/${id}`)

// Evidence
export const fetchEvidencesByActivity = (activityId) =>
  fetchCollection(`/evidences?activity=${activityId}`)
export const fetchEvidencesByArea = (areaAssignmentId) =>
  fetchCollection(`/evidences?areaAssignment=${areaAssignmentId}`)

export const uploadEvidence = (activityId, file, originalName) => {
  const formData = new FormData()
  formData.append('file', file)
  formData.append('activityId', activityId)
  if (originalName) formData.append('originalName', originalName)
  return api.post('/evidence/upload', formData, { headers: { 'Content-Type': 'multipart/form-data' } }).then(r => r.data)
}

export const uploadAreaEvidence = (areaAssignmentId, file, originalName) => {
  const formData = new FormData()
  formData.append('file', file)
  formData.append('areaAssignmentId', areaAssignmentId)
  if (originalName) formData.append('originalName', originalName)
  return api.post('/evidence/upload', formData, { headers: { 'Content-Type': 'multipart/form-data' } }).then(r => r.data)
}

export const downloadEvidence = (evidenceId, fallbackFilename = `evidence-${evidenceId}`) =>
  api.get(`/evidence/${evidenceId}/download`, { responseType: 'blob' }).then((response) => {
    const filename = extractDispositionFilename(response.headers?.['content-disposition'], fallbackFilename)
    triggerBlobDownload(response.data, filename)
    return filename
  })

// Gantt and PDF Reports
export const fetchAllGantt = () => api.get('/gantt').then(r => r.data)
export const fetchGantt = (cycleId) => api.get(`/gantt/${cycleId}`).then(r => r.data)
export const downloadReport = (cycleId) =>
  api.get(`/report/${cycleId}`, { responseType: 'blob' }).then((response) => {
    const filename = extractDispositionFilename(
      response.headers?.['content-disposition'],
      `AACCUP_Report_${cycleId}.pdf`
    )
    triggerBlobDownload(response.data, filename)
    return filename
  })

// Users (Admin)
export const fetchUsers = () => fetchCollection('/users')
export const createUser = (data) => api.post('/users', data)
export const updateUser = (id, data) =>
  api.patch(`/users/${id}`, data, { headers: { 'Content-Type': 'application/merge-patch+json' } })
export const resetUserPassword = (id, newPassword) =>
  api.post(`/admin/users/${id}/reset-password`, { newPassword }, { headers: { 'Content-Type': 'application/json' } })

// IA and AC Assignments
export const createInternalAccreditorAssignment = (data) => api.post('/internal_accreditor_assignments', data)
export const fetchInternalAccreditorAssignments = () => fetchCollection('/internal_accreditor_assignments')
export const deleteInternalAccreditorAssignment = (id) => api.delete(`/internal_accreditor_assignments/${id}`)

export const fetchAreaCoordinatorAssignments = () => fetchCollection('/area_coordinator_assignments')
export const createAreaCoordinatorAssignment = (data) => api.post('/area_coordinator_assignments', data)
export const deleteAreaCoordinatorAssignment = (id) => api.delete(`/area_coordinator_assignments/${id}`)

// SAR Recommendations
export const fetchSarRecommendations = (areaAssignmentId) =>
  fetchCollection(`/sar_recommendations?areaAssignment=${areaAssignmentId}`)
export const createSarRecommendation = (data) => api.post('/sar_recommendations', data)
export const updateSarRecommendation = (id, data) =>
  api.patch(`/sar_recommendations/${id}`, data, { headers: { 'Content-Type': 'application/merge-patch+json' } })

// Notifications
export const fetchNotifications = () => fetchCollection('/notifications')
export const fetchUnreadCount = () => api.get('/notifications/unread-count').then(r => r.data.count)
export const markNotificationRead = (id) =>
  api.patch(`/notifications/${id}`, { readAt: new Date().toISOString() }, { headers: { 'Content-Type': 'application/merge-patch+json' } })

export default api
