"""Transfer old root-owned private files to the site's existing PHP user."""

import os
import stat
import sys


directory, uid, gid = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
directory_flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
root = os.open(directory, directory_flags)
try:
    device = os.fstat(root).st_dev
    for _, folders, files, parent in os.fwalk(".", topdown=True, follow_symlinks=False, dir_fd=root):
        info = os.fstat(parent)
        if info.st_dev != device:
            folders.clear()
            continue
        if info.st_uid == 0:
            os.fchown(parent, uid, gid)
        for name in files:
            try:
                info = os.stat(name, dir_fd=parent, follow_symlinks=False)
                if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_nlink != 1 or info.st_dev != device:
                    continue
                file = os.open(name, os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW, dir_fd=parent)
                try:
                    actual = os.fstat(file)
                    if (actual.st_dev, actual.st_ino, actual.st_nlink, actual.st_uid) == (device, info.st_ino, 1, 0):
                        os.fchown(file, uid, gid)
                finally:
                    os.close(file)
            except FileNotFoundError:
                continue
finally:
    os.close(root)
