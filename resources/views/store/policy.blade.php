<x-policy-page
    :heading="$policy->renderedHeading()"
    :description="$policy->renderedDescription()"
    :updated="$policy->updatedAt"
    :sections="$sections">
{!! $html !!}
</x-policy-page>
