#include <errno.h>
#include <grp.h>
#include <spawn.h>
#include <unistd.h>

int getdtablesize(void)
{
    return (int)sysconf(_SC_OPEN_MAX);
}

int initgroups(const char *user, gid_t group)
{
    errno = ENOSYS;
    return -1;
}

int posix_spawnp(pid_t *pid, const char *file, const posix_spawn_file_actions_t *actions,
                 const posix_spawnattr_t *attributes, char *const argv[], char *const envp[])
{
    return ENOSYS;
}
