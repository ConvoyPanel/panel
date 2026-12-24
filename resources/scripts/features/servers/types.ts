import { ImageDefinition } from '@/types/image'
import { PaginatedResult } from '@/utils/http.ts'

export enum DeploymentStatus {
    Pending = 'pending',
    Running = 'running',
    Completed = 'completed',
    Failed = 'failed',
}

export enum DeploymentType {
    Install = 'install',
    Reinstall = 'reinstall',
    Delete = 'delete',
    Import = 'import',
    Migrate = 'migrate',
    Restore = 'restore',
}

export enum ProgressMode {
    Determinate = 'determinate',
    Indeterminate = 'indeterminate',
}

export interface DeploymentStep {
    id: number
    name: string
    status: DeploymentStatus
    progressMode: ProgressMode
    sequence: number
    progressCurrent: number
    progressTotal: number
    startedAt: Date | null
    completedAt: Date | null
    /** Why it failed; null unless it did. */
    errorCode: App.Enums.Server.FailureCause | null
    /** The cause as a sentence that names nothing on the node. */
    errorReason: string | null
    /** Proxmox's or Anchor's own words. Only staff get them. */
    errorMessage: string | null
    /** Set while the step waits for a node that isn't answering. */
    wait: {
        since: Date
        /** Staff only, and null when it isn't known which node it is. */
        node: string | null
        /** After how many minutes the migration is undone; null if it won't be. */
        undoneAfterMinutes: number | null
    } | null
}

export interface Deployment {
    id: number
    serverId: number
    /** What was chosen. */
    imageDefinitionId: number | null
    /** What it was actually built from — a rebuild of the image cannot change it. */
    imageVersionId: number | null
    status: DeploymentStatus
    type: DeploymentType
    shouldStartOnCompletion: boolean
    requestedAt: Date
    completedAt: Date | null
    /** Whether it can still be canceled: a migration, or a rebuild that downloads its image. */
    isCancelable: boolean
    /** It was canceled, and is being undone. */
    isCanceling: boolean
    /** A migration that failed on its new node, whose steps that are left can be tried again. */
    isResumable: boolean
    image?: ImageDefinition
    steps: DeploymentStep[]
    /** What a failed install was started with, for someone who may start it again. */
    settings: App.Data.Server.Deployments.InstallSettingsData | null
    /** What a restore restored. */
    backupName: string | null
}

export interface Backup {
    id: number
    uuid: string
    serverId: number
    storageId: number
    name: string
    description: string | null
    isLocked: boolean
    /** What started it: somebody's click, or a schedule or policy coming due. */
    trigger: App.Enums.Server.Backup.BackupTrigger
    /** The schedule or policy that took it, while that still exists. */
    scheduleName: string | null
    errorCode: BackupErrorCode | null
    // Raw failure detail from Proxmox; only present for admins (may leak node
    // internals), so treat it as optional even on a failed backup.
    errorMessage: string | null
    fileName: string
    /** All of the server's disks, which is what a restore writes. */
    size: number
    /**
     * What it added to a Proxmox Backup Server, which counts toward the storage
     * limit. Null on another storage, or when Proxmox didn't say.
     */
    addedSize: number | null
    /** Percent written so far, while it runs. Null before the first report. */
    progress: number | null
    /** Its file was deleted outside Convoy, so it can't be restored. */
    isMissing: boolean
    /**
     * It stayed on another node when the server moved. It can't be restored
     * from there, only deleted.
     */
    isLeftBehind: boolean
    /** That node, for staff. */
    leftOnNode: string | null
    /** Of a VM Convoy doesn't know as the server's. Only an administrator can restore it. */
    isUnrecognized: boolean
    /** The server may have a disk added after it, which a restore keeps. */
    hasNewerDisks: boolean
    completedAt: Date | null
    createdAt: Date
}

// Mirrors App\Enums\Server\Backup\BackupErrorCode. A stable, client-safe code
// the backend classifies raw failures into; unknown reasons fall through to Other.
export enum BackupErrorCode {
    StorageExceeded = 'storage_exceeded',
    Timeout = 'timeout',
    LimitReached = 'limit_reached',
    ArchiveMissing = 'archive_missing',
    NamespaceShared = 'namespace_shared',
    StorageUnreachable = 'storage_unreachable',
    Other = 'other',
}

export type PaginatedBackups = PaginatedResult<Backup> & {
    // Quota figures spanning every non-failed backup, not just the current page.
    backupCount: number
    backupSize: number
    /** False when backups go to a Proxmox Backup Server, which has no such option. */
    canCompress: boolean
}
