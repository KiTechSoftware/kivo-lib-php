# Release to Packagist

Set the repository variable `KIVO_QUALIFICATION_SHA` to a reviewed commit of
`daijingroup/kivo` containing `scripts/qualify-library.py`. For a private
workspace, set `KIVO_WORKSPACE_READ_TOKEN` with read access.

Register the package on Packagist and set PACKAGIST_USERNAME and PACKAGIST_API_TOKEN.

The workflow requires a GitHub-hosted Ubuntu runner with the library toolchain. Update the package version where
applicable, then push the matching `vX.Y.Z` tag. The workflow qualifies,
tests and packages the library before publishing and creating a GitHub release.

See the [workspace release guide](https://github.com/daijingroup/kivo/blob/main/docs/releasing.md)
for registry setup and credentials.
