import { useState } from 'react'

import { type PasswordRecipe, toRecipe } from './password-generator.ts'

const storageKey = 'convoy:password-recipe'

const read = () => {
    try {
        return toRecipe(JSON.parse(localStorage.getItem(storageKey) ?? 'null'))
    } catch {
        return toRecipe(null)
    }
}

/** What Generate makes, as this browser last chose it. */
const usePasswordRecipe = () => {
    const [recipe, setRecipe] = useState(read)

    const remember = (next: PasswordRecipe) => {
        setRecipe(next)
        localStorage.setItem(storageKey, JSON.stringify(next))
    }

    return [recipe, remember] as const
}

export default usePasswordRecipe
