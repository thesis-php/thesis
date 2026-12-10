# Documentation site

Use the monorepo tag of each package as the source of its versioned pages.
Older tags can predate the README regions and still have a readable guide.
Unversioned component and chapter URLs redirect to the same page under the highest stable version, or dev until one exists.
The dev server redirects them to dev.
Build the workflow revision with all tags. A maintenance release dispatches the Pages workflow on main.
