import { tagsSchema } from '@/features/nodes/api.ts'
import type { PaginatedResult } from '@/utils/http.ts'
import { z } from 'zod'

export type Relay = App.Data.Anchor.RelayData
export type PaginatedRelays = PaginatedResult<Relay>

/** The one-shot install command handed back when a token is issued. */
export type AnchorEnrollment = App.Data.Anchor.AnchorEnrollmentData
export type EnrollmentKey = App.Data.Anchor.AnchorEnrollmentKeyData
export type PaginatedEnrollmentKeys = PaginatedResult<EnrollmentKey>

/** The panel's identity key, and which key each installation has pinned. */
export type PanelKey = App.Data.Anchor.PanelKeyData
export type PanelKeyInstallation = App.Data.Anchor.PanelKeyInstallationData

export const relaySchema = z.object({
    name: z.string().min(1).max(191),
    publicUrl: z.url(),
    // Blank means the panel's own APP_URL, which is right for relays that can
    // resolve it.
    panelUrlOverride: z.union([z.url(), z.literal('')]),
})

/** How long a key lives. `null` is deliberately reachable only on purpose. */
export const enrollmentKeySchema = z.object({
    name: z.string().min(1).max(191),
    mode: z.enum(['any', 'agent', 'relay']),
    maxUses: z.string(),
    expiresInMinutes: z.string(),
    tags: tagsSchema.optional(),
})
