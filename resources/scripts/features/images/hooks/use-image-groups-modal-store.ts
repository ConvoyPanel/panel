import createModalStore from '@/hooks/create-modal-store.ts'
import { ImageGroup } from '@/types/image.ts'

const useImageGroupsModalStore = createModalStore<
    ImageGroup,
    'edit' | 'delete'
>()

export default useImageGroupsModalStore
