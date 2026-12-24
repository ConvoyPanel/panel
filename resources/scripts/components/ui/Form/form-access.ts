import { createContext, useContext } from 'react'

const FormAccessContext = createContext(true)

export const FormAccessProvider = FormAccessContext.Provider

/** Whether the role may save the form around it. See `Form`'s `permission`. */
export const useFormAccess = () => useContext(FormAccessContext)
