/**
 * What a preset fills in, by the names and in the units of a new server. Null
 * leaves a field to whoever applies it. A speed limit is the exception: null is
 * no limit, and one the preset says nothing about isn't there.
 */
export type ServerPresetSettings = App.Data.Server.ServerPresetSettingsData

export interface ServerPreset {
    uuid: string
    name: string
    description: string | null
    settings: ServerPresetSettings
    createdAt: Date
    updatedAt: Date
}
