import type { ServerPreset } from '@/types/server-preset.ts'

export const rawDataToServerPreset = (
    raw: App.Data.Server.ServerPresetData
): ServerPreset => ({
    uuid: raw.uuid,
    name: raw.name,
    description: raw.description,
    settings: raw.settings,
    createdAt: new Date(raw.createdAt),
    updatedAt: new Date(raw.updatedAt),
})
