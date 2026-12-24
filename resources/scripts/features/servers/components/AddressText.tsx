import { Fragment } from 'react'

/** An address that wraps between the groups of an IPv6 one, not inside a group. */
const AddressText = ({ address }: { address: string }) =>
    (address.match(/[^:]+:*|:+/g) ?? []).map((group, index) => (
        <Fragment key={index}>
            {group}
            {group.endsWith(':') && <wbr />}
        </Fragment>
    ))

export default AddressText
