import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'

import type { PaginatedResponse } from '@/lib/api'

export type Webhook = App.Data.Webhook.WebhookData

export type WebhookDelivery = App.Data.Webhook.WebhookDeliveryData

export type WebhookDeliveryStatus = App.Enums.Webhook.WebhookDeliveryStatus

export type PaginatedWebhooks = PaginatedResponse<Webhook>

export type PaginatedWebhookDeliveries = PaginatedResponse<WebhookDelivery>

/** The subscription entry that matches every event. */
export const ALL_EVENTS = '*'

export const deliveryStatusLabels: Record<
    WebhookDeliveryStatus,
    MessageDescriptor
> = {
    pending: msg`Pending`,
    succeeded: msg`Delivered`,
    failed: msg`Failed`,
}

/** Tried at least once and waiting for its next try, rather than for its turn. */
export const isRetrying = (delivery: WebhookDelivery) =>
    delivery.status === 'pending' && delivery.nextAttemptAt !== null

/** What the list and the detail page call a webhook: its description, else its URL. */
export const webhookName = (webhook: Webhook) =>
    webhook.description || webhook.url

/**
 * A compact summary of a subscription, for the list. Entries can be patterns,
 * so they are named rather than counted as events.
 */
export const summarizeEvents = (events: string[]): string => {
    if (events.includes(ALL_EVENTS)) return t`All events`
    if (events.length <= 2) return events.join(', ')

    const [first, ...rest] = events
    const count = rest.length

    return plural(count, {
        one: `${first} and # more`,
        other: `${first} and # more`,
    })
}

/**
 * Whether a subscription entry covers an event: the exact name, or a pattern
 * with `*` wildcards (`server.*`). Mirrors `WebhookEvents::matches`.
 */
export const entryMatches = (entry: string, event: string): boolean => {
    if (entry === event) return true
    if (!entry.includes('*')) return false

    const pattern = entry
        .split('*')
        .map(part => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&'))
        .join('.*')

    return new RegExp(`^${pattern}$`).test(event)
}

const groupLabels: Record<
    string,
    { label: MessageDescriptor; allLabel: MessageDescriptor } | undefined
> = {
    server: { label: msg`Servers`, allLabel: msg`All server events` },
    admin: { label: msg`Admin`, allLabel: msg`All admin events` },
    account: { label: msg`Accounts`, allLabel: msg`All account events` },
    auth: {
        label: msg`Authentication`,
        allLabel: msg`All authentication events`,
    },
}

export interface EventGroup {
    /** The first segment of the event names, e.g. `server`. */
    prefix: string
    label: string
    /** Names the checkbox that picks the whole group. */
    allLabel: string
    /** The pattern that subscribes to the whole group, e.g. `server.*`. */
    pattern: string
    events: string[]
}

/** Event names grouped by their first segment, in the order the API lists them. */
export const groupEvents = (events: string[]): EventGroup[] => {
    const groups = new Map<string, EventGroup>()

    for (const event of events) {
        const prefix = event.split('.')[0]
        const labels = groupLabels[prefix]
        const group = groups.get(prefix) ?? {
            prefix,
            label: labels ? i18n._(labels.label) : prefix,
            allLabel: labels
                ? i18n._(labels.allLabel)
                : t`All ${prefix} events`,
            pattern: `${prefix}.*`,
            events: [],
        }

        group.events.push(event)
        groups.set(prefix, group)
    }

    return [...groups.values()]
}
