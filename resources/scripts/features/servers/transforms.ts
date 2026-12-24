import { Backup, BackupErrorCode } from '@/features/servers/types.ts'
import { ServerResources } from '@/types/server'

export const rawDataToServerResources = (data: any): ServerResources => ({
    usedBytes: data.usedBytes,
    totalBytes: data.totalBytes,
})

export const rawDataToBackup = (data: any): Backup => ({
    id: data.id,
    uuid: data.uuid,
    serverId: data.serverId,
    storageId: data.storageId,
    name: data.name,
    description: data.description,
    isLocked: data.isLocked,
    trigger: data.trigger ?? 'manual',
    scheduleName: data.scheduleName ?? null,
    errorCode: (data.errorCode as BackupErrorCode) ?? null,
    errorMessage: data.errorMessage ?? null,
    fileName: data.fileName,
    size: data.size,
    addedSize: data.addedSize ?? null,
    progress: data.progress ?? null,
    isMissing: data.isMissing ?? false,
    isLeftBehind: data.isLeftBehind ?? false,
    leftOnNode: data.leftOnNode ?? null,
    isUnrecognized: data.isUnrecognized ?? false,
    hasNewerDisks: data.hasNewerDisks ?? false,
    completedAt: data.completedAt ? new Date(data.completedAt) : null,
    createdAt: new Date(data.createdAt),
})
