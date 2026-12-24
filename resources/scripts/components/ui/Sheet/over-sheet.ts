import { createContext, useContext } from 'react'

/** Whether what renders here is right inside a sheet. */
export const OverSheetContext = createContext(false)

/**
 * For a dialog or drawer: a sheet doesn't step back for one, as a dialog does,
 * so it needs its own scrim. Base UI leaves out the backdrop of anything nested
 * unless `forceRender` is set.
 */
export const useOverSheet = () => useContext(OverSheetContext)
