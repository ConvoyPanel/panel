import { plural, t } from '@lingui/core/macro'
import type { z } from 'zod'

type Issue = z.core.$ZodRawIssue

/** Nothing was filled in, whatever the schema calls that. */
const isBlank = (value: unknown) =>
    value === undefined || value === null || value === ''

const tooSmall = ({
    origin,
    minimum,
    inclusive,
    exact,
}: Extract<Issue, { code: 'too_small' }>) => {
    const count = Number(minimum)

    if (origin === 'string') {
        if (exact)
            return plural(count, {
                one: 'Must be # character',
                other: 'Must be # characters',
            })

        return count <= 1
            ? t`Required`
            : plural(count, {
                  one: 'Must be at least # character',
                  other: 'Must be at least # characters',
              })
    }

    if (origin === 'array' || origin === 'set')
        return t`Choose at least ${count}`

    if (origin === 'number' || origin === 'int')
        return inclusive
            ? t`Must be at least ${count}`
            : t`Must be more than ${count}`

    return undefined
}

const tooBig = ({
    origin,
    maximum,
    inclusive,
    exact,
}: Extract<Issue, { code: 'too_big' }>) => {
    const count = Number(maximum)

    if (origin === 'string')
        return exact
            ? plural(count, {
                  one: 'Must be # character',
                  other: 'Must be # characters',
              })
            : plural(count, {
                  one: 'Must be at most # character',
                  other: 'Must be at most # characters',
              })

    if (origin === 'array' || origin === 'set')
        return t`Choose at most ${count}`

    if (origin === 'number' || origin === 'int')
        return inclusive
            ? t`Must be at most ${count}`
            : t`Must be less than ${count}`

    return undefined
}

const invalidFormat = (issue: Extract<Issue, { code: 'invalid_format' }>) => {
    if (isBlank(issue.input)) return t`Required`

    switch (issue.format) {
        case 'email':
            return t`Enter a valid email address`
        case 'url':
            return t`Enter a full URL, starting with https://`
        case 'ipv4':
            return t`Enter an IPv4 address`
        case 'ipv6':
            return t`Enter an IPv6 address`
        default:
            // The library would print the pattern itself.
            return t`Not in the right format`
    }
}

/**
 * What a form says when a schema has no message of its own for a rule, in the
 * short style of the ones that do. The library's wording is for programmers
 * ("Too small: expected string to have >=1 characters") and only remains for
 * the rules left out here, which no form uses.
 */
export const zodMessage = (issue: Issue): string | undefined => {
    switch (issue.code) {
        case 'invalid_type':
            if (isBlank(issue.input)) return t`Required`
            if (issue.expected === 'int') return t`Must be a whole number`
            if (issue.expected === 'number') return t`Enter a number`

            return undefined
        case 'invalid_value':
            return isBlank(issue.input) ? t`Required` : t`Choose an option`
        case 'too_small':
            return tooSmall(issue)
        case 'too_big':
            return tooBig(issue)
        case 'not_multiple_of': {
            const step = Number(issue.divisor)

            return step === 1
                ? t`Must be a whole number`
                : t`Must be a multiple of ${step}`
        }
        case 'invalid_format':
            return invalidFormat(issue)
        default:
            return undefined
    }
}
