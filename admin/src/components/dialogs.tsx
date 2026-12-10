import { Check, Copy } from 'lucide-react'
import { useState } from 'react'
import { useDeleteUser, useDeletionImpact, type DeletionImpact } from '../lib/queries'
import type { User } from '../lib/types'
import { useToast } from './toast'
import { Button, ErrorNotice, Field, Modal, Spinner, Textarea } from './ui'

interface ReasonDialogProps {
  open: boolean
  onClose: () => void
  title: string
  description?: string
  confirmLabel: string
  reasonRequired?: boolean
  pending?: boolean
  error?: unknown
  onConfirm: (reason: string) => void
}

/** Confirm a destructive action, optionally with a reason (reject, block). */
export function ReasonDialog(props: ReasonDialogProps) {
  // Mounted only while open, so the reason starts empty every time.
  return props.open ? <ReasonDialogBody {...props} /> : null
}

function ReasonDialogBody({ onClose, title, description, confirmLabel, reasonRequired, pending, error, onConfirm }: ReasonDialogProps) {
  const [reason, setReason] = useState('')
  const missing = reasonRequired && !reason.trim()

  return (
    <Modal
      open
      onClose={onClose}
      title={title}
      description={description}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="danger" loading={pending} disabled={missing} onClick={() => onConfirm(reason.trim())}>
            {confirmLabel}
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <ErrorNotice error={error} />
        <Field label={reasonRequired ? 'Reason' : 'Reason (optional)'} hint={reasonRequired ? 'The technician is shown this reason.' : undefined}>
          {(id) => <Textarea id={id} value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} autoFocus />}
        </Field>
      </div>
    </Modal>
  )
}

/** Shown once after provisioning or a PIN reset; the PIN is not retrievable later. */
export function TemporaryPinDialog({ pin, name, onClose }: { pin: string | null; name: string; onClose: () => void }) {
  const [copied, setCopied] = useState(false)

  async function copy() {
    if (!pin) return
    try {
      await navigator.clipboard.writeText(pin)
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    } catch {
      // clipboard blocked; the PIN is still on screen
    }
  }

  return (
    <Modal
      open={pin !== null}
      onClose={onClose}
      title="Temporary PIN"
      description={`Give this PIN to ${name}. They must choose a new PIN the first time they sign in.`}
      footer={<Button onClick={onClose}>Done</Button>}
    >
      <div className="flex items-center justify-between gap-4 rounded-lg bg-slate-50 px-4 py-4 ring-1 ring-inset ring-slate-200">
        <span className="font-mono text-3xl font-semibold tracking-[0.4em] text-slate-900">{pin}</span>
        <Button variant="secondary" size="sm" icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />} onClick={copy}>
          {copied ? 'Copied' : 'Copy'}
        </Button>
      </div>
      <p className="mt-3 text-xs text-slate-500">This PIN won't be shown again. If it's lost, reset the PIN again.</p>
    </Modal>
  )
}

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

/**
 * Delete a user. The server decides: people with history are archived (hidden,
 * can't sign in, past timesheets kept, restorable); everyone else is erased.
 * The dialog shows which, with the numbers, before anything happens.
 */
export function DeleteUserDialog({ user, open, onClose, onDone }: { user: User; open: boolean; onClose: () => void; onDone: (result: 'archived' | 'deleted') => void }) {
  const impact = useDeletionImpact(user.id, open)
  const del = useDeleteUser()
  const toast = useToast()
  const data = impact.data

  // Only mention entries that exist; nothing at all for an unused account.
  const records = data
    ? (() => {
        const shifts = data.shiftsWorked + data.shiftsMissed
        const parts = [shifts > 0 && `${plural(shifts, 'shift')} with timesheet entries`, data.documents > 0 && plural(data.documents, 'document')].filter(Boolean)
        if (parts.length) return parts.join(' and ')
        return data.mode === 'archive' ? 'existing records' : null
      })()
    : null

  const refusal: Record<NonNullable<DeletionImpact['blockedBy']>, string> = {
    CANNOT_DELETE_SELF: "You can't delete your own account.",
    ALREADY_ARCHIVED: 'This user is already deleted.',
    USER_ON_SHIFT: `${user.fullName} is on shift right now. Check them out before deleting.`,
  }

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={`Delete ${user.fullName}?`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Cancel
          </Button>
          <Button
            variant="danger"
            loading={del.isPending}
            disabled={!data || data.blockedBy !== null}
            onClick={() =>
              del.mutate(user.id, {
                onSuccess: (res) => {
                  toast.success(`${user.fullName} deleted.`)
                  onDone(res.result)
                },
              })
            }
          >
            Delete
          </Button>
        </>
      }
    >
      <div className="space-y-3 text-sm text-slate-700">
        <ErrorNotice error={impact.error ?? del.error} />
        {impact.isLoading && (
          <div className="flex justify-center py-6">
            <Spinner />
          </div>
        )}
        {data?.blockedBy && <p className="rounded-lg bg-amber-50 px-3 py-2 text-amber-800 ring-1 ring-inset ring-amber-200">{refusal[data.blockedBy]}</p>}
        {data && !data.blockedBy && (
          <>
            <p>Are you sure you want to delete {user.fullName}?</p>
            {records && <p className="text-slate-500">{user.fullName} has {records}.</p>}
          </>
        )}
      </div>
    </Modal>
  )
}
