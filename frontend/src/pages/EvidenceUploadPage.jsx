import { useState, useRef } from 'react'
import { useParams, useNavigate } from 'react-router-dom'
import { uploadEvidence, uploadAreaEvidence } from '../api'
import Layout from '../components/Layout'
import { useAuth } from '../context/useAuth'
import { formatFileSize, formatDateTime } from '../utils'

const MAX_BYTES = 20 * 1024 * 1024
const ACCEPTED = '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png'

export default function EvidenceUploadPage() {
  const { activityId, areaAssignmentId } = useParams()
  const navigate = useNavigate()
  const { isProgramHead, isAdmin, isAreaCoordinator } = useAuth()
  const fileInputRef = useRef(null)

  const [file, setFile] = useState(null)
  const [originalName, setOriginalName] = useState('')
  const [isUploading, setIsUploading] = useState(false)
  const [successDetail, setSuccessDetail] = useState(null) // { name, uploadedAt }
  const [error, setError] = useState('')
  const [isDragOver, setIsDragOver] = useState(false)

  const validateAndSet = (selected) => {
    if (!selected) return
    setError('')
    if (selected.size > MAX_BYTES) {
      setError(`File is too large (${formatFileSize(selected.size)}). Maximum size is 20 MB.`)
      return
    }
    setFile(selected)
    if (!originalName) setOriginalName(selected.name)
  }

  const handleInputChange = (e) => validateAndSet(e.target.files[0])

  const handleDrop = (e) => {
    e.preventDefault()
    setIsDragOver(false)
    validateAndSet(e.dataTransfer.files[0])
  }

  const handleDragOver = (e) => { e.preventDefault(); setIsDragOver(true) }
  const handleDragLeave = () => setIsDragOver(false)

  const handleSubmit = async (e) => {
    e.preventDefault()
    if (!file) return

    setIsUploading(true)
    setSuccessDetail(null)
    setError('')

    try {
      let res
      if (areaAssignmentId) {
        res = await uploadAreaEvidence(areaAssignmentId, file, originalName)
      } else {
        res = await uploadEvidence(activityId, file, originalName)
      }
      const uploadedName = originalName || file.name
      const uploadedAt = res?.uploadedAt || res?.data?.uploadedAt || null
      setSuccessDetail({ name: uploadedName, uploadedAt })
      setFile(null)
      setOriginalName('')
      if (fileInputRef.current) fileInputRef.current.value = ''
    } catch (err) {
      setError(err.response?.data?.detail || 'Failed to upload evidence. Please try again.')
    } finally {
      setIsUploading(false)
    }
  }

  const canUpload = isProgramHead() || isAdmin() || isAreaCoordinator()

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
        <h1 className="text-lg font-semibold text-ink">Upload evidence</h1>
        <p className="text-sm text-muted-text mt-1">
          {areaAssignmentId
            ? `Area assignment #${areaAssignmentId}`
            : `Compliance activity #${activityId}`}
        </p>
      </div>

      <div className="max-w-lg">
        {!canUpload ? (
          <div className="bg-surface border border-border rounded-md px-5 py-8 text-center">
            <div className="flex items-center justify-center w-10 h-10 bg-border/30 rounded-md mx-auto mb-3">
              <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.5" className="text-muted">
                <path strokeLinecap="round" strokeLinejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
              </svg>
            </div>
            <p className="text-sm text-muted-text">You do not have permission to upload evidence.</p>
          </div>
        ) : (
          <>
            {/* Success confirmation — polished peak-end moment */}
            {successDetail && (
              <div className="flex items-start gap-2.5 bg-ok/5 border border-ok/20 rounded-md px-4 py-3 mb-5">
                <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2" className="flex-shrink-0 mt-0.5 text-ok">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7"/>
                </svg>
                <div>
                  <p className="text-sm font-medium text-ok-text">Evidence uploaded</p>
                  <p className="text-xs text-muted-text mt-0.5">
                    <span className="font-medium text-ink">{successDetail.name}</span>
                    {successDetail.uploadedAt && (
                      <> uploaded at {formatDateTime(successDetail.uploadedAt)}</>
                    )}
                  </p>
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
              {/* Drop zone */}
              <div
                onDrop={handleDrop}
                onDragOver={handleDragOver}
                onDragLeave={handleDragLeave}
                onClick={() => fileInputRef.current?.click()}
                className={`
                  relative border-2 border-dashed rounded-md px-6 py-10 text-center cursor-pointer
                  transition-colors duration-150
                  ${isDragOver
                    ? 'border-accent bg-accent/5'
                    : file
                    ? 'border-ok/40 bg-ok/5'
                    : 'border-border bg-surface hover:border-accent/40'
                  }
                `}
              >
                <input
                  ref={fileInputRef}
                  id="file-upload"
                  type="file"
                  onChange={handleInputChange}
                  accept={ACCEPTED}
                  className="sr-only"
                />

                {file ? (
                  <div className="flex items-center justify-center gap-3">
                    <div className="flex items-center justify-center w-10 h-10 bg-ok/10 rounded-md">
                      <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.75" className="text-ok">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                      </svg>
                    </div>
                    <div className="text-left">
                      <p className="text-sm font-medium text-ink truncate max-w-xs">{file.name}</p>
                      <p className="text-xs text-muted-text">{formatFileSize(file.size)}</p>
                    </div>
                  </div>
                ) : (
                  <>
                    <div className="flex items-center justify-center w-10 h-10 bg-border/30 rounded-md mx-auto mb-3">
                      <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="1.5" className="text-muted">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                      </svg>
                    </div>
                    <p className="text-sm text-muted-text">
                      Drop a file here, or <span className="text-accent">click to browse</span>
                    </p>
                    <p className="text-xs text-muted-text mt-1">
                      PDF, DOCX, XLSX, PPTX, JPG, PNG &mdash; max 20 MB
                    </p>
                  </>
                )}
              </div>

              {/* Display name */}
              <div>
                <label htmlFor="display-name" className="block text-xs font-medium text-ink mb-1.5">
                  Display name <span className="text-muted-text font-normal">(optional)</span>
                </label>
                <input
                  id="display-name"
                  type="text"
                  value={originalName}
                  onChange={e => setOriginalName(e.target.value)}
                  placeholder="e.g. Faculty_Manual_2024.pdf"
                  className="w-full border border-border bg-surface rounded-md px-3 py-2 text-sm text-ink placeholder:text-muted-text focus:outline-none focus:border-accent focus:ring-2 focus:ring-accent/15 transition"
                />
              </div>

              <div className="flex items-center gap-3 pt-1">
                <button
                  type="button"
                  onClick={() => navigate(-1)}
                  className="text-sm font-medium text-muted-text hover:text-ink border border-border bg-panel hover:bg-surface px-4 py-2 rounded-md transition-colors"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={!file || isUploading}
                  className="bg-accent text-panel font-semibold text-sm px-4 py-2 rounded-md transition-opacity hover:opacity-90 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  {isUploading ? (
                    <span className="flex items-center gap-2">
                      <svg className="animate-spin" width="13" height="13" viewBox="0 0 24 24" fill="none">
                        <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" strokeDasharray="32" strokeDashoffset="8"/>
                      </svg>
                      Uploading…
                    </span>
                  ) : 'Upload evidence'}
                </button>
              </div>
            </form>
          </>
        )}
      </div>
    </Layout>
  )
}
