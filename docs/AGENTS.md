# Documentation site

Use the monorepo tag of each package as the source of its versioned pages.
Older tags can predate the README regions and still have a readable guide.
The published unversioned URL follows the highest stable version, or dev until one exists.
The dev server shows the working tree at the unversioned URL.
Build the workflow revision with all tags. A maintenance release dispatches the Pages workflow on main.
